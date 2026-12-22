<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

final class ProxyListParser
{
    private const IP_PORT_RE = '/(?<!\d)(\d{1,3}(?:\.\d{1,3}){3}):(\d{1,5})(?!\d)/';

    /**
     * @return list<string> Sorted unique IPv4:port entries
     */
    public function parse(string $text): array
    {
        if (preg_match_all(self::IP_PORT_RE, $text, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        $entries = [];
        foreach ($matches as $match) {
            $ip = $match[1];
            $port = (int) $match[2];
            if (!self::isValidIpv4($ip) || $port < 1 || $port > 65535) {
                continue;
            }

            $entries[$ip.':'.$port] = true;
        }

        $result = array_keys($entries);
        sort($result, SORT_STRING);

        return $result;
    }

    public static function isValidIpv4(string $ip): bool
    {
        $parts = explode('.', $ip);
        if (count($parts) !== 4) {
            return false;
        }

        foreach ($parts as $part) {
            if ($part === '' || !ctype_digit($part)) {
                return false;
            }

            if (strlen($part) > 1 && $part[0] === '0') {
                return false;
            }

            if (strlen($part) > 3 || (int) $part > 255) {
                return false;
            }
        }

        return true;
    }
}
