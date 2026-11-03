<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\AutoAction;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\ActionLogInterface;
use Panth\AiVisibility\Api\AutoActionInterface;
use Panth\AiVisibility\Api\AutoActionRunnerInterface;
use Panth\AiVisibility\Api\RecommendationRepositoryInterface as Recs;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Finding;
use Panth\AiVisibility\Service\Recommendation\Ranking;
use Psr\Log\LoggerInterface;

/**
 * Runs the selected auto-actions (actions are registered in di.xml, item name = rule code).
 *
 * Safety, in this order:
 * - Global kill switch auto_actions/enabled: checked when the run starts AND again before every single
 *   action. The re-check also reads the saved default-scope value from core_config_data, so switching it
 *   off in the admin stops a run that is already going (if the value cannot be read the run stops).
 * - Only rules selected in auto_actions/rules that have a registered action, only store views with the
 *   module enabled, only when the action isAvailable() for that store view.
 * - At most auto_actions/daily_limit items per UTC day over all actions (items of auto-actions logged
 *   today count, undone ones too: what was sent stays sent).
 * - Idempotent: never two auto-actions at once for a recommendation, and never again after an undo. The
 *   candidate query skips recommendations with a pending auto-action (not verified yet) or an undone one
 *   (the merchant took it back: an undo is never redone by a later run), the open -> applied claim is a
 *   conditional update, and the same check is repeated inside the claiming transaction. Once the nightly
 *   verification has finished an auto-action (verified or insufficient) and the engine reopens the same
 *   recommendation (same fingerprint, e.g. new never-crawled products of the store view), it is acted on
 *   again with its current evidence.
 * - Candidates are taken in the order of the one recommendation ranking (Ranking: impact x feedback x
 *   effectiveness multiplier), the same order as the recommendations page, dashboard card and weekly email.
 * - Every store view / action that is skipped because the module is disabled there or the action is not
 *   available (e.g. Panth IndexNow missing, off or without an API key) is named in the result message.
 * Each action is logged in panth_aiv_action like a manual fix (same verify_after, metric and status
 * pending, so the nightly verification treats it exactly the same) with origin "auto", applied_by "auto",
 * subjects = the items the action actually touched and auto_payload = what execute() returned. When an
 * action touches nothing the log row is removed again and the recommendation is open as before.
 * undo() works whatever the kill switch says (undoing is always safe): it marks the action undone (never
 * verified), lets the action recall what it still can and reopens the recommendation. Verified actions
 * keep their verdict and cannot be undone, as for manual fixes. Real rows only.
 */
class Runner implements AutoActionRunnerInterface
{
    /**
     * Most open recommendations looked at per run
     */
    public const MAX_CANDIDATES = 200;

    public const CONFIG_TABLE = 'core_config_data';

    /**
     * Auto-actions of a recommendation that keep it from being acted on (alias "a"): still pending, or undone
     */
    private const BLOCKING = 'a.origin = :origin AND (a.status IN (:pending, :undone) OR a.undone_at IS NOT NULL)';

    /**
     * @var array<string, AutoActionInterface>
     */
    private array $actions = [];

    /**
     * @param Config $config
     * @param ResourceConnection $resource
     * @param Recs $recommendations
     * @param DateTime $dateTime
     * @param Json $json
     * @param LoggerInterface $logger
     * @param Ranking $ranking
     * @param AutoActionInterface[] $actions
     */
    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resource,
        private readonly Recs $recommendations,
        private readonly DateTime $dateTime,
        private readonly Json $json,
        private readonly LoggerInterface $logger,
        private readonly Ranking $ranking,
        array $actions = []
    ) {
        foreach ($actions as $action) {
            if ($action instanceof AutoActionInterface) {
                $this->actions[$action->ruleCode()] = $action;
            }
        }
    }

    /**
     * @inheritdoc
     */
    public function run(bool $dryRun = false): array
    {
        $result = ['enabled' => false, 'actions' => [], 'items' => 0, 'message' => '', 'errors' => []];
        if (!$this->killSwitchOn()) {
            $result['message'] = (string)__('Auto-actions are switched off (global kill switch). Nothing was done.');
            return $result;
        }
        $result['enabled'] = true;
        $selected = array_values(array_intersect($this->config->autoActionsRules(), array_keys($this->actions)));
        if ($selected === []) {
            $result['message'] = (string)__('No fix is selected for auto-actions. Nothing was done.');
            return $result;
        }
        $limit = $this->config->autoActionsDailyLimit();
        $remaining = max(0, $limit - $this->itemsToday());
        if ($remaining <= 0) {
            $result['message'] = (string)__('The daily limit of %1 item(s) is used up. Nothing was done.', $limit);
            return $result;
        }

        $stopped = false;
        $skipped = [];
        foreach ($this->candidates($selected) as $candidate) {
            if ($remaining <= 0) {
                break;
            }
            // Re-checked before every action: switching auto-actions off stops a running batch.
            if (!$this->killSwitchOn()) {
                $stopped = true;
                break;
            }
            $storeId = (int)$candidate['store_id'];
            $action = $this->actions[(string)$candidate['rule_code']];
            try {
                if (!$this->config->isEnabled($storeId)) {
                    $skipped[$storeId . '|'] = (string)__(
                        'Store view %1 was skipped: AI Visibility is disabled there.',
                        $storeId
                    );
                    continue;
                }
                if (!$action->isAvailable($storeId)) {
                    $skipped[$storeId . '|' . $action->ruleCode()] = (string)__(
                        'Store view %1 was skipped: "%2" is not available there (the module it needs is missing,'
                        . ' switched off or not configured for that store view).',
                        $storeId,
                        $action->label()
                    );
                    continue;
                }
                $done = $dryRun
                    ? $this->plan($action, (int)$candidate['rec_id'], $remaining)
                    : $this->apply($action, (int)$candidate['rec_id'], $remaining);
            } catch (\Throwable $e) {
                $result['errors'][] = sprintf('recommendation %d: %s', (int)$candidate['rec_id'], $e->getMessage());
                $this->logger->warning(sprintf(
                    'Panth AI Visibility: auto-action for recommendation %d failed: %s',
                    (int)$candidate['rec_id'],
                    $e->getMessage()
                ));
                continue;
            }
            if ($done === null || $done['items'] <= 0) {
                continue;
            }
            $items = min($remaining, $done['items']);
            $result['actions'][] = $done + ['rule_code' => (string)$candidate['rule_code'], 'store_id' => $storeId];
            $result['items'] += $items;
            $remaining -= $items;
        }

        $count = count($result['actions']);
        if ($count === 0 && $skipped !== []) {
            $result['message'] = $dryRun
                ? (string)__('Dry run: no auto-action could run.')
                : (string)__('No auto-action could run.');
        } else {
            $result['message'] = $dryRun
                ? (string)__('Dry run: %1 auto-action(s) would touch %2 item(s).', $count, $result['items'])
                : (string)__('%1 auto-action(s) touched %2 item(s).', $count, $result['items']);
        }
        if ($stopped) {
            $result['stopped'] = true;
            $result['message'] .= ' ' . __('Stopped early: auto-actions were switched off.');
        }
        if ($skipped !== []) {
            ksort($skipped);
            $result['skipped'] = array_values($skipped);
            $result['message'] .= ' ' . implode(' ', $result['skipped']);
        }
        return $result;
    }

    /**
     * @inheritdoc
     */
    public function undo(int $actionId): array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            'SELECT * FROM ' . $this->table(ActionLogInterface::TABLE) . ' WHERE action_id = :id',
            ['id' => $actionId]
        );
        if (!$row) {
            throw new LocalizedException(__('Action %1 does not exist.', $actionId));
        }
        if (($row['origin'] ?? self::ORIGIN_MANUAL) !== self::ORIGIN_AUTO) {
            throw new LocalizedException(__('Action %1 is not an auto-action.', $actionId));
        }
        if (($row['status'] ?? '') === ActionLogInterface::STATUS_UNDONE || !empty($row['undone_at'])) {
            throw new LocalizedException(__('Action %1 is already undone.', $actionId));
        }
        if (($row['status'] ?? '') !== ActionLogInterface::STATUS_PENDING) {
            throw new LocalizedException(__('Action %1 was already verified and cannot be undone.', $actionId));
        }
        $now = gmdate('Y-m-d H:i:s', (int)$this->dateTime->gmtTimestamp());
        // Claim first: only one request can move the action from pending to undone.
        $claimed = $connection->update(
            $this->table(ActionLogInterface::TABLE, false),
            ['status' => ActionLogInterface::STATUS_UNDONE, 'undone_at' => $now],
            ['action_id = ?' => $actionId, 'status = ?' => ActionLogInterface::STATUS_PENDING, 'undone_at IS NULL']
        );
        if ((int)$claimed !== 1) {
            throw new LocalizedException(__('Action %1 is already undone.', $actionId));
        }

        $payload = $this->decode($row['auto_payload'] ?? null);
        $items = max(0, (int)($payload['items'] ?? 0));
        $action = $this->actions[(string)($row['rule_code'] ?? '')] ?? null;
        if ($action === null) {
            $result = [
                'undone' => 0,
                'kept' => $items,
                'message' => (string)__(
                    'The auto-action of this fix is no longer installed; nothing could be recalled.'
                ),
            ];
        } else {
            try {
                $raw = $action->undo($payload);
                $result = [
                    'undone' => max(0, (int)($raw['undone'] ?? 0)),
                    'kept' => max(0, (int)($raw['kept'] ?? 0)),
                    'message' => (string)($raw['message'] ?? ''),
                ];
                if (isset($raw['already_queued'])) {
                    $result['already_queued'] = max(0, (int)$raw['already_queued']);
                }
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf(
                    'Panth AI Visibility: undoing auto-action %d failed: %s',
                    $actionId,
                    $e->getMessage()
                ));
                $result = [
                    'undone' => 0,
                    'kept' => $items,
                    'message' => (string)__('The action is marked undone, but its changes could not be recalled.'),
                ];
            }
        }
        try {
            $payload['undo'] = $result + ['at' => $now];
            $connection->update(
                $this->table(ActionLogInterface::TABLE, false),
                ['auto_payload' => (string)$this->json->serialize($payload)],
                ['action_id = ?' => $actionId]
            );
            $recId = (int)($row['rec_id'] ?? 0);
            if ($recId > 0) {
                $rec = $this->recommendations->get($recId);
                if ($rec !== null && ($rec['status'] ?? '') === Recs::STATUS_APPLIED) {
                    $this->recommendations->setStatus($recId, Recs::STATUS_OPEN);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Panth AI Visibility: finishing the undo of auto-action %d failed: %s',
                $actionId,
                $e->getMessage()
            ));
        }
        return $result;
    }

    /**
     * @inheritdoc
     */
    public function actions(): array
    {
        return $this->actions;
    }

    /**
     * Whether the global kill switch allows auto-actions right now
     *
     * Both the loaded configuration and the saved default-scope row must say "on"; a saved "off" wins
     * over a configuration this process loaded earlier. Any error counts as "off".
     *
     * @return bool
     */
    public function killSwitchOn(): bool
    {
        try {
            if (!$this->config->autoActionsEnabled()) {
                return false;
            }
            $connection = $this->resource->getConnection();
            $saved = $connection->fetchOne(
                'SELECT value FROM ' . $this->table(self::CONFIG_TABLE)
                . ' WHERE path = :path AND scope = :scope AND scope_id = 0',
                ['path' => Config::XML_PATH_AUTO_ACTIONS_ENABLED, 'scope' => 'default']
            );
            return $saved === false || $saved === null || (int)$saved === 1;
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Panth AI Visibility: auto-action kill switch could not be read: ' . $e->getMessage()
            );
            return false;
        }
    }

    /**
     * Open real recommendations of the selected rules without a pending or undone auto-action, best rank first
     *
     * @param string[] $ruleCodes
     * @return array<int, array{rec_id: int, rule_code: string, store_id: int}>
     */
    private function candidates(array $ruleCodes): array
    {
        $bind = ['status' => Recs::STATUS_OPEN] + $this->blockingBind();
        $in = [];
        foreach (array_values($ruleCodes) as $i => $code) {
            $bind['r' . $i] = $code;
            $in[] = ':r' . $i;
        }
        $rank = $this->ranking->expression($bind, null, false, (int)$this->dateTime->gmtTimestamp());
        $sql = 'SELECT r.rec_id, r.rule_code, r.store_id, ' . $rank . ' AS rank_score FROM '
            . $this->table(Recs::TABLE) . ' AS r'
            . ' WHERE r.status = :status AND r.is_simulated = 0 AND r.rule_code IN (' . implode(', ', $in) . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->table(ActionLogInterface::TABLE) . ' AS a'
            . ' WHERE a.rec_id = r.rec_id AND ' . self::BLOCKING . ')'
            . ' ORDER BY rank_score DESC, r.affected_count DESC, r.rec_id ASC LIMIT ' . self::MAX_CANDIDATES;
        $out = [];
        foreach ($this->resource->getConnection()->fetchAll($sql, $bind) as $row) {
            $code = (string)($row['rule_code'] ?? '');
            if (isset($this->actions[$code])) {
                $out[] = ['rec_id' => (int)$row['rec_id'], 'rule_code' => $code, 'store_id' => (int)$row['store_id']];
            }
        }
        return $out;
    }

    /**
     * Bind values of BLOCKING
     *
     * @return array<string, string>
     */
    private function blockingBind(): array
    {
        return [
            'origin' => self::ORIGIN_AUTO,
            'pending' => ActionLogInterface::STATUS_PENDING,
            'undone' => ActionLogInterface::STATUS_UNDONE,
        ];
    }

    /**
     * Items auto-actions touched today (UTC), undone ones included
     *
     * @return int
     */
    private function itemsToday(): int
    {
        $today = gmdate('Y-m-d', (int)$this->dateTime->gmtTimestamp()) . ' 00:00:00';
        $payloads = $this->resource->getConnection()->fetchCol(
            'SELECT auto_payload FROM ' . $this->table(ActionLogInterface::TABLE)
            . ' WHERE origin = :origin AND is_simulated = 0 AND applied_at >= :today',
            ['origin' => self::ORIGIN_AUTO, 'today' => $today]
        );
        $items = 0;
        foreach ($payloads as $payload) {
            $items += max(0, (int)($this->decode($payload)['items'] ?? 0));
        }
        return $items;
    }

    /**
     * Dry run of one action: what it would touch
     *
     * @param AutoActionInterface $action
     * @param int $recId
     * @param int $limit
     * @return array{rec_id: int, items: int}|null
     */
    private function plan(AutoActionInterface $action, int $recId, int $limit): ?array
    {
        $rec = $this->recommendations->get($recId);
        if ($rec === null || ($rec['status'] ?? '') !== Recs::STATUS_OPEN || !empty($rec['is_simulated'])) {
            return null;
        }
        $payload = $action->execute($rec, $limit, true);
        return ['rec_id' => $recId, 'items' => max(0, (int)($payload['items'] ?? 0))];
    }

    /**
     * Claim the recommendation, log the action, run it and store what it did
     *
     * @param AutoActionInterface $action
     * @param int $recId
     * @param int $limit
     * @return array{rec_id: int, items: int, action_id: int}|null null when another run got there first
     * @throws \Throwable
     */
    private function apply(AutoActionInterface $action, int $recId, int $limit): ?array
    {
        $rec = $this->recommendations->get($recId);
        if ($rec === null || ($rec['status'] ?? '') !== Recs::STATUS_OPEN || !empty($rec['is_simulated'])) {
            return null;
        }
        $nowTs = (int)$this->dateTime->gmtTimestamp();
        $now = gmdate('Y-m-d H:i:s', $nowTs);
        $appliedDay = (int)strtotime(gmdate('Y-m-d', $nowTs) . ' 00:00:00 UTC');
        $verifyAfter = gmdate('Y-m-d', $appliedDay + ($this->config->verifyWindowDays() + 1) * 86400);
        $actionTable = $this->table(ActionLogInterface::TABLE, false);

        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            $claimed = $connection->update(
                $this->table(Recs::TABLE, false),
                ['status' => Recs::STATUS_APPLIED, 'status_changed_at' => $now],
                ['rec_id = ?' => $recId, 'status = ?' => Recs::STATUS_OPEN]
            );
            $duplicate = (int)$claimed === 1 ? $connection->fetchOne(
                'SELECT a.action_id FROM ' . $this->table(ActionLogInterface::TABLE) . ' AS a'
                . ' WHERE a.rec_id = :rec AND ' . self::BLOCKING . ' LIMIT 1',
                ['rec' => $recId] + $this->blockingBind()
            ) : false;
            if ((int)$claimed !== 1 || ($duplicate !== false && $duplicate !== null)) {
                $connection->rollBack();
                return null;
            }
            $connection->insert($actionTable, [
                'rec_id' => $recId,
                'rule_code' => mb_substr((string)($rec['rule_code'] ?? ''), 0, Finding::MAX_RULE_CODE),
                'store_id' => max(0, (int)($rec['store_id'] ?? 0)),
                'metric' => mb_substr((string)($rec['metric'] ?? ''), 0, Finding::MAX_METRIC),
                'subjects' => '[]',
                'note' => null,
                'applied_by' => self::APPLIED_BY_AUTO,
                'applied_at' => $now,
                'undone_at' => null,
                'verify_after' => $verifyAfter,
                'status' => ActionLogInterface::STATUS_PENDING,
                'origin' => self::ORIGIN_AUTO,
                'auto_payload' => (string)$this->json->serialize(['items' => 0, 'subjects' => []]),
                'is_simulated' => 0,
            ]);
            $actionId = (int)$connection->lastInsertId($actionTable);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        try {
            $payload = $action->execute($rec, $limit, false);
        } catch (\Throwable $e) {
            $this->release($actionId, $recId);
            throw $e;
        }
        $items = max(0, (int)($payload['items'] ?? 0));
        if ($items === 0) {
            $this->release($actionId, $recId);
            return ['rec_id' => $recId, 'items' => 0, 'action_id' => 0];
        }
        $subjects = $this->subjects($payload['subjects'] ?? null);
        if ($subjects === []) {
            $subjects = $this->subjects($rec['evidence'][Recs::EVIDENCE_SUBJECTS] ?? null);
        }
        $payload['items'] = $items;
        $payload['subjects'] = $subjects;
        $connection->update(
            $actionTable,
            [
                'subjects' => (string)$this->json->serialize($subjects),
                'auto_payload' => (string)$this->json->serialize($payload),
            ],
            ['action_id = ?' => $actionId]
        );
        return ['rec_id' => $recId, 'items' => $items, 'action_id' => $actionId];
    }

    /**
     * Remove the log row of an action that touched nothing and reopen its recommendation
     *
     * @param int $actionId
     * @param int $recId
     * @return void
     */
    private function release(int $actionId, int $recId): void
    {
        try {
            $connection = $this->resource->getConnection();
            $connection->delete(
                $this->table(ActionLogInterface::TABLE, false),
                ['action_id = ?' => $actionId, 'status = ?' => ActionLogInterface::STATUS_PENDING]
            );
            $connection->update(
                $this->table(Recs::TABLE, false),
                [
                    'status' => Recs::STATUS_OPEN,
                    'status_changed_at' => gmdate('Y-m-d H:i:s', (int)$this->dateTime->gmtTimestamp()),
                ],
                ['rec_id = ?' => $recId, 'status = ?' => Recs::STATUS_APPLIED]
            );
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Panth AI Visibility: releasing auto-action %d failed: %s',
                $actionId,
                $e->getMessage()
            ));
        }
    }

    /**
     * Unique, non-empty subject refs (cut to the column limit)
     *
     * @param mixed $list
     * @return string[]
     */
    private function subjects($list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = trim(mb_substr(trim((string)$item), 0, Finding::MAX_SUBJECT_REF));
            if ($item !== '') {
                $out[$item] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * Decode a JSON column to an array ([] when empty or invalid)
     *
     * @param mixed $value
     * @return array
     */
    private function decode($value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }
        try {
            $decoded = $this->json->unserialize($value);
        } catch (\InvalidArgumentException $e) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Prefixed table name, quoted for SQL strings unless $quoted is false
     *
     * @param string $name
     * @param bool $quoted
     * @return string
     */
    private function table(string $name, bool $quoted = true): string
    {
        $table = $this->resource->getTableName($name);
        return $quoted ? $this->resource->getConnection()->quoteIdentifier($table) : $table;
    }
}
