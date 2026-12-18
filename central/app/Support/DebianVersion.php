<?php

namespace App\Support;

/** Debian version ordering, as `dpkg --compare-versions` does it (epoch, upstream, revision; `~` sorts first). */
final class DebianVersion
{
    public static function compare(string $a, string $b): int
    {
        [$epochA, $upstreamA, $revisionA] = self::split($a);
        [$epochB, $upstreamB, $revisionB] = self::split($b);
        if ($epochA !== $epochB) {
            return $epochA <=> $epochB;
        }

        return self::fragment($upstreamA, $upstreamB) ?: self::fragment($revisionA, $revisionB);
    }

    /** @return array{0: int, 1: string, 2: string} */
    private static function split(string $version): array
    {
        $epoch = 0;
        if (preg_match('/\A(\d+):(.*)\z/s', $version, $m)) {
            [$epoch, $version] = [(int) $m[1], $m[2]];
        }
        $dash = strrpos($version, '-');

        return $dash === false ? [$epoch, $version, ''] : [$epoch, substr($version, 0, $dash), substr($version, $dash + 1)];
    }

    /** dpkg's verrevcmp: alternate non-digit runs (compared by weight) and digit runs (compared as numbers). */
    private static function fragment(string $a, string $b): int
    {
        while ($a !== '' || $b !== '') {
            preg_match('/\A\D*/', $a, $ma);
            preg_match('/\A\D*/', $b, $mb);
            [$textA, $textB] = [$ma[0], $mb[0]];
            for ($i = 0, $n = max(strlen($textA), strlen($textB)); $i < $n; $i++) {
                $diff = self::weight($textA[$i] ?? '') <=> self::weight($textB[$i] ?? '');
                if ($diff !== 0) {
                    return $diff;
                }
            }
            $a = substr($a, strlen($textA));
            $b = substr($b, strlen($textB));

            preg_match('/\A\d*/', $a, $ma);
            preg_match('/\A\d*/', $b, $mb);
            [$numA, $numB] = [ltrim($ma[0], '0'), ltrim($mb[0], '0')];
            // As strings: a long run of digits does not overflow.
            $diff = strlen($numA) <=> strlen($numB) ?: strcmp($numA, $numB) <=> 0;
            if ($diff !== 0) {
                return $diff;
            }
            $a = substr($a, strlen($ma[0]));
            $b = substr($b, strlen($mb[0]));
        }

        return 0;
    }

    /** `~` before the end of the string, the end before letters, letters before anything else. */
    private static function weight(string $char): int
    {
        return match (true) {
            $char === '~' => -1,
            $char === '' => 0,
            ctype_alpha($char) => ord($char),
            default => ord($char) + 256,
        };
    }
}
