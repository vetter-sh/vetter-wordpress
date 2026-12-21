<?php
/**
 * Vetter list core: parse a Vetter IP list and look up addresses in it.
 *
 * Framework-neutral and dependency-free (PHP 7.2+). Each plugin ships its own
 * copy under its own namespace or class prefix.
 *
 * Every entry (IPv4, IPv6, single address or CIDR range) becomes a 16-byte
 * start/end pair. IPv4 is stored as IPv4-mapped IPv6 (::ffff:a.b.c.d) so both
 * families sort together. Ranges are sorted and merged, then packed into one
 * binary string (32 bytes per range). A lookup is a binary search over that
 * string, so checking an address costs about 14 comparisons for 10,000 entries.
 *
 * License: GPL-2.0-or-later
 */


if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vetter_List
{
    const RECORD = 32;

    /**
     * Parse a list body.
     *
     * @param string $body     Downloaded text.
     * @param int    $max      Refuse lists with more entries than this.
     * @return array|null      ['packed' => string, 'entries' => int, 'ranges' => int, 'generated' => string|null]
     *                         or null when the body does not look like an IP list.
     */
    public static function parse($body, $max = 500000)
    {
        if (!is_string($body)) {
            return null;
        }
        $body = ltrim($body, "\xEF\xBB\xBF");
        $trim = ltrim($body);
        if ($trim !== '' && $trim[0] === '<') {
            return null; // an HTML error page, not a list
        }

        $header = false;
        $generated = null;
        $ranges = array();
        $bad = 0;
        $entries = 0;

        foreach (preg_split('/\r\n|\r|\n/', $body) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($line[0] === '#' || $line[0] === ';') {
                if (strpos($line, '# Vetter') === 0) {
                    $header = true;
                }
                if ($generated === null && preg_match('/Generated (\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z)/', $line, $m)) {
                    $generated = $m[1];
                }
                continue;
            }
            // Drop inline comments and anything after the address (CSV-style extras).
            $line = preg_split('/[\s,;#]/', $line, 2)[0];
            $range = self::range($line);
            if ($range === null) {
                $bad++;
                continue;
            }
            $ranges[] = $range;
            $entries++;
            if ($entries > $max) {
                return null;
            }
        }

        if ($entries === 0 && !$header) {
            return null;
        }
        if ($bad > max(5, (int) ($entries / 100))) {
            return null; // more than 1% junk: not a list we understand
        }

        $packed = self::pack($ranges);
        return array(
            'packed'    => $packed,
            'entries'   => $entries,
            'ranges'    => (int) (strlen($packed) / self::RECORD),
            'generated' => $generated,
        );
    }

    /**
     * Turn free text (one address or CIDR per line, # comments allowed) into a packed string.
     * Used for the allow list. Invalid lines are skipped.
     */
    public static function packText($text)
    {
        $ranges = array();
        foreach (preg_split('/[\r\n,]+/', (string) $text) as $line) {
            $line = trim(preg_split('/[\s#]/', trim($line), 2)[0]);
            if ($line === '') {
                continue;
            }
            $range = self::range($line);
            if ($range !== null) {
                $ranges[] = $range;
            }
        }
        return self::pack($ranges);
    }

    /** True when the text holds only valid addresses/ranges (blank lines and # comments allowed). */
    public static function invalidLines($text)
    {
        $bad = array();
        foreach (preg_split('/[\r\n,]+/', (string) $text) as $line) {
            $line = trim(preg_split('/[\s#]/', trim($line), 2)[0]);
            if ($line !== '' && self::range($line) === null) {
                $bad[] = $line;
            }
        }
        return $bad;
    }

    /** Is $ip inside any range of $packed? */
    public static function contains($packed, $ip)
    {
        if (!is_string($packed) || $packed === '' || strlen($packed) % self::RECORD !== 0) {
            return false;
        }
        $bin = self::toBin($ip);
        if ($bin === null) {
            return false;
        }
        $lo = 0;
        $hi = (int) (strlen($packed) / self::RECORD) - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            $off = $mid * self::RECORD;
            $start = substr($packed, $off, 16);
            if (strcmp($bin, $start) < 0) {
                $hi = $mid - 1;
                continue;
            }
            $end = substr($packed, $off + 16, 16);
            if (strcmp($bin, $end) > 0) {
                $lo = $mid + 1;
                continue;
            }
            return true;
        }
        return false;
    }

    /** Number of ranges in a packed string. */
    public static function count($packed)
    {
        return is_string($packed) ? (int) (strlen($packed) / self::RECORD) : 0;
    }

    /** True for a valid public or private IPv4/IPv6 address. */
    public static function isIp($ip)
    {
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    /** True for loopback, private and link-local addresses: never blocked. */
    public static function isLocal($ip)
    {
        if (!self::isIp($ip)) {
            return false;
        }
        if (strpos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = substr($ip, 7);
        }
        if ($ip === '::1' || strpos($ip, '127.') === 0) {
            return true;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    // ---------------------------------------------------------------------

    /** "a.b.c.d", "a.b.c.d/n", "x::y", "x::y/n" -> [start16, end16] or null. */
    private static function range($entry)
    {
        $prefix = null;
        if (strpos($entry, '/') !== false) {
            list($addr, $len) = explode('/', $entry, 2);
            if ($len === '' || !ctype_digit($len)) {
                return null;
            }
            $prefix = (int) $len;
        } else {
            $addr = $entry;
        }
        $isV4 = filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $isV6 = !$isV4 && filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (!$isV4 && !$isV6) {
            return null;
        }
        if ($isV4) {
            if ($prefix === null) {
                $prefix = 32;
            }
            if ($prefix > 32) {
                return null;
            }
            $prefix += 96;
        } else {
            if ($prefix === null) {
                $prefix = 128;
            }
            if ($prefix > 128) {
                return null;
            }
        }
        $bin = self::toBin($addr);
        if ($bin === null) {
            return null;
        }
        $start = '';
        $end = '';
        for ($i = 0; $i < 16; $i++) {
            $bits = max(0, min(8, $prefix - $i * 8));
            $mask = $bits === 0 ? 0 : (0xFF << (8 - $bits)) & 0xFF;
            $byte = ord($bin[$i]);
            $start .= chr($byte & $mask);
            $end .= chr(($byte & $mask) | (~$mask & 0xFF));
        }
        return array($start, $end);
    }

    /** Address -> 16 bytes (IPv4 as ::ffff:a.b.c.d), or null. */
    private static function toBin($ip)
    {
        if (!is_string($ip) || $ip === '') {
            return null;
        }
        $ip = trim($ip, " \t[]");
        $pct = strpos($ip, '%'); // zone index, e.g. fe80::1%eth0
        if ($pct !== false) {
            $ip = substr($ip, 0, $pct);
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 4) {
            return str_repeat("\0", 10) . "\xFF\xFF" . $bin;
        }
        return strlen($bin) === 16 ? $bin : null;
    }

    /** Sort, merge overlapping/adjacent ranges, pack. */
    private static function pack(array $ranges)
    {
        if (!$ranges) {
            return '';
        }
        usort($ranges, function ($a, $b) {
            return strcmp($a[0], $b[0]);
        });
        $out = '';
        list($cs, $ce) = $ranges[0];
        $n = count($ranges);
        for ($i = 1; $i < $n; $i++) {
            list($s, $e) = $ranges[$i];
            if (strcmp($s, $ce) <= 0 || $s === self::inc($ce)) {
                if (strcmp($e, $ce) > 0) {
                    $ce = $e;
                }
                continue;
            }
            $out .= $cs . $ce;
            $cs = $s;
            $ce = $e;
        }
        return $out . $cs . $ce;
    }

    /** 16-byte big-endian increment (wraps to itself at the top). */
    private static function inc($bin)
    {
        for ($i = 15; $i >= 0; $i--) {
            $b = ord($bin[$i]);
            if ($b < 255) {
                return substr($bin, 0, $i) . chr($b + 1) . str_repeat("\0", 15 - $i);
            }
        }
        return $bin;
    }
}
