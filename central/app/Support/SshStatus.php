<?php

namespace App\Support;

/**
 * OpenSSH summary derived at each inventory from the `ssh` section (agent 0.8), stored in
 * `servers.ssh_version`, `ssh_pq_kex` and `ssh_rsa`. Untrusted agent data: anything malformed is unknown.
 *
 * - `pq_kex`: the server offers a hybrid post-quantum key exchange (ML-KEM with X25519 or NIST P-256, or
 *   Streamlined NTRU Prime with X25519), recognised by prefix so later variants count too. Clients pick
 *   the first algorithm of their own list the server offers, and recent clients put these first, so
 *   "offered" is what matters. It protects sessions recorded today from later decryption.
 * - `rsa`: RSA is still in use, through an RSA host key or RSA user keys being accepted.
 */
class SshStatus
{
    /** Prefixes of the hybrid post-quantum key exchanges (sntrup761x25519 since OpenSSH 8.5, mlkem768x25519 since 9.9, mlkem768nistp256 later). */
    public const PQ_KEX_PREFIXES = ['mlkem', 'sntrup'];

    /** Post-quantum signatures in key and algorithm names (`ssh-mldsa44-ed25519@openssh.com` since OpenSSH 10.4). */
    public const PQ_SIGNATURE_MARKS = ['mldsa', 'slhdsa'];

    /** @return array{ssh_version: ?string, ssh_pq_kex: ?bool, ssh_rsa: ?bool} */
    public static function summary(?array $data): array
    {
        $config = is_array($data['config'] ?? null) ? $data['config'] : null;

        return [
            'ssh_version' => self::version($data['version'] ?? null),
            'ssh_pq_kex' => $config === null ? null : self::pqKex($config),
            'ssh_rsa' => $config === null ? null : self::rsa($config, $data['host_keys'] ?? null),
        ];
    }

    /** `9.6p1`, or null: only this shape is kept, since it reaches the list, filters and Ansible. */
    public static function version(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A\d{1,3}\.\d{1,3}(p\d{1,3})?\z/', $value) ? $value : null;
    }

    /** @param array<string, mixed> $config */
    public static function pqKex(array $config): bool
    {
        return array_filter(self::strings($config['kexalgorithms'] ?? null), [self::class, 'isPq']) !== [];
    }

    /** RSA host keys loaded, or RSA signatures accepted for user keys. */
    public static function rsa(array $config, mixed $hostKeys): bool
    {
        return self::rsaHostKeys($hostKeys) !== []
            || array_filter(self::strings($config['pubkeyacceptedalgorithms'] ?? null), [self::class, 'isRsa']) !== [];
    }

    /** @return list<array{path: string, bits: ?int}> */
    public static function rsaHostKeys(mixed $hostKeys): array
    {
        $rows = [];
        foreach (is_array($hostKeys) ? $hostKeys : [] as $key) {
            if (is_array($key) && ($key['type'] ?? null) === 'ssh-rsa') {
                $rows[] = [
                    'path' => is_string($key['path'] ?? null) ? $key['path'] : '',
                    'bits' => is_int($key['bits'] ?? null) ? $key['bits'] : null,
                ];
            }
        }

        return $rows;
    }

    public static function isRsa(string $algorithm): bool
    {
        return str_starts_with($algorithm, 'ssh-rsa') || str_starts_with($algorithm, 'rsa-sha2-');
    }

    /** A hybrid post-quantum key exchange. */
    public static function isPq(string $algorithm): bool
    {
        foreach (self::PQ_KEX_PREFIXES as $prefix) {
            if (str_starts_with($algorithm, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** A key type or signature algorithm with a post-quantum part (hybrid or not). */
    public static function isPqSignature(string $algorithm): bool
    {
        foreach (self::PQ_SIGNATURE_MARKS as $mark) {
            if (str_contains($algorithm, $mark)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> types of the post-quantum host keys loaded */
    public static function pqHostKeyTypes(mixed $hostKeys): array
    {
        $types = [];
        foreach (is_array($hostKeys) ? $hostKeys : [] as $key) {
            if (is_array($key) && is_string($key['type'] ?? null) && self::isPqSignature($key['type'])) {
                $types[] = $key['type'];
            }
        }

        return array_values(array_unique($types));
    }

    /** @return array{label: string, color: string} badge of the post-quantum key exchange */
    public static function pqBadge(?bool $pqKex): array
    {
        return match ($pqKex) {
            true => ['label' => 'KEX post-quantique', 'color' => 'success'],
            false => ['label' => 'Sans KEX post-quantique', 'color' => 'danger'],
            null => ['label' => 'Inconnu', 'color' => 'gray'],
        };
    }

    /** @return list<string> */
    public static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }
}
