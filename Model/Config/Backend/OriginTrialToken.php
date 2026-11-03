<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Model\Config\Backend;

use Magento\Framework\Exception\LocalizedException;
use Panth\AiVisibility\Model\Config;

/**
 * Validates and normalises the Chrome origin trial token before it is saved (and cleans the page cache on
 * change, like every value printed into storefront pages).
 *
 * Chrome shows the token inside a meta tag, so a whole <meta http-equiv="origin-trial" content="X"> is
 * often pasted: X is taken from its content attribute. Whitespace and line breaks (a wrapped copy) are
 * removed. What is left must be a base64 token of at most Config::WEBMCP_TOKEN_MAX_LENGTH characters,
 * exactly what Config::webmcpOriginTrialToken() prints, otherwise the save stops with a clear message
 * instead of storing a token that would silently never be printed.
 */
class OriginTrialToken extends PageCacheValue
{
    /**
     * @inheritdoc
     */
    public function beforeSave()
    {
        $value = $this->getValue();
        $this->setValue(self::normalize(is_scalar($value) ? (string)$value : ''));
        return parent::beforeSave();
    }

    /**
     * The token to store ('' = none)
     *
     * @param string $raw
     * @return string
     * @throws LocalizedException
     */
    public static function normalize(string $raw): string
    {
        $token = $raw;
        if (stripos($token, '<meta') !== false || stripos($token, 'content=') !== false) {
            if (!preg_match('#\bcontent\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $token, $m)) {
                throw new LocalizedException(
                    __('Chrome Origin Trial Token: paste only the token (the value of the meta tag\'s content attribute).')
                );
            }
            $token = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
        }
        $token = (string)preg_replace('/\s+/', '', $token);
        if ($token === '') {
            return '';
        }
        if (strlen($token) > Config::WEBMCP_TOKEN_MAX_LENGTH) {
            throw new LocalizedException(
                __('Chrome Origin Trial Token: the token is longer than %1 characters.', Config::WEBMCP_TOKEN_MAX_LENGTH)
            );
        }
        if (!preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $token)) {
            throw new LocalizedException(
                __('Chrome Origin Trial Token: the token may only contain letters, digits, "+", "/" and up to two "=" at the end. Paste the token exactly as Chrome shows it.')
            );
        }
        return $token;
    }
}
