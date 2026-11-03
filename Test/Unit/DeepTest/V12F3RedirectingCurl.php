<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\DeepTest;

use Magento\Framework\HTTP\Client\Curl;

/**
 * Magento Curl client whose transfer replays what curl reports for https://example.com/old-gptbot.json
 * (301 -> https://example.com/gptbot.json, 200):
 * - with CURLOPT_FOLLOWLOCATION on: the whole followed chain in one transfer (the client keeps the FIRST
 *   status line, 301, with the final body: the defect);
 * - with it off: only the 301 response, as real curl does; the new URL then answers 200.
 * (Fix round: the original fake always replayed the followed chain, even when the updater asked curl not
 * to follow, which real curl never does.)
 */
class V12F3RedirectingCurl extends Curl
{
    private const OLD = 'https://example.com/old-gptbot.json';

    /**
     * @inheritdoc
     */
    protected function makeRequest($method, $uri, $params = [])
    {
        $follow = !empty($this->_curlUserOptions[CURLOPT_FOLLOWLOCATION]);
        $redirect = [
            "HTTP/1.1 301 Moved Permanently\r\n",
            "Location: https://example.com/gptbot.json\r\n",
            "\r\n",
        ];
        $final = [
            "HTTP/1.1 200 OK\r\n",
            "Content-Type: application/json\r\n",
            "\r\n",
        ];
        $list = '{"prefixes":[{"ipv4Prefix":"20.171.206.0/24"}]}';
        if ($uri === self::OLD) {
            $lines = $follow ? array_merge($redirect, $final) : $redirect;
            $body = $follow ? $list : '<html><body>Moved</body></html>';
        } else {
            $lines = $final;
            $body = $list;
        }
        $this->_headerCount = 0;
        $this->_responseHeaders = [];
        foreach ($lines as $line) {
            $this->parseHeaders(null, $line);
        }
        $this->_responseBody = $body;
    }
}
