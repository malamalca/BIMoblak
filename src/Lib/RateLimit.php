<?php
declare(strict_types=1);

namespace App\Lib;

use Cake\Cache\Cache;

/**
 * Count attempts in a fixed time window. The file cache cannot increment atomically, so a lock guards the counter.
 */
final class RateLimit
{
    /**
     * A limit of zero or less turns the check off.
     */
    public function __construct(private string $name, private int $limit, private int $seconds)
    {
    }

    /**
     * An IPv6 client can choose any address in its /64 network. Count the network as one source.
     */
    public static function address(string $ip): string
    {
        $bytes = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? inet_pton($ip) : false;

        return $bytes === false || str_starts_with($bytes, str_repeat("\0", 10) . "\xff\xff")
            ? $ip : bin2hex(substr($bytes, 0, 8)) . '/64';
    }

    /**
     * Reserve an attempt before the expensive check. Return false when the window is used up.
     */
    public function hit(string $subject): bool
    {
        if ($this->limit <= 0) {
            return true;
        }

        return $this->change($subject, fn(int $count): ?int => $count < $this->limit ? $count + 1 : null);
    }

    /**
     * Return a reserved attempt that turned out to be legitimate.
     */
    public function release(string $subject): void
    {
        $this->change($subject, static fn(int $count): int => max(0, $count - 1));
    }

    /**
     * Forget the attempts of a subject.
     */
    public function clear(string $subject): void
    {
        $this->change($subject, static fn(): int => 0);
    }

    /**
     * Read and write the counter under one lock. A null result leaves the counter and its expiry unchanged.
     *
     * @param callable(int): ?int $next
     */
    private function change(string $subject, callable $next): bool
    {
        $key = 'limit_' . hash('sha256', $this->name . "\0" . $subject);
        $lock = fopen(TMP . 'rate-limit.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            $cache = Cache::pool('limits');
            $saved = $cache->get($key);
            $now = time();
            if (!is_array($saved) || $saved['until'] <= $now) {
                $saved = ['count' => 0, 'until' => $now + $this->seconds];
            }
            $count = $next($saved['count']);
            if ($count === null) {
                return false;
            }
            if ($count === 0) {
                $cache->delete($key);
            } else {
                $cache->set($key, ['count' => $count] + $saved, $saved['until'] - $now);
            }

            return true;
        } finally {
            if ($lock) {
                fclose($lock);
            }
        }
    }
}
