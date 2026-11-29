<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FailoverStore;
use Illuminate\Support\Facades\Cache;
use LogicException;

final class MagicLinkTokenService
{
    public const int EXPIRY_MINUTES = 15;

    public function issue(User $user, string $token): void
    {
        Cache::put($this->key($user, $token), true, now()->addMinutes(self::EXPIRY_MINUTES));
    }

    public function isAvailable(User $user, string $token): bool
    {
        $key = $this->key($user, $token);

        return Cache::has($key) && ! Cache::has("{$key}:consumed");
    }

    public function consume(User $user, string $token): bool
    {
        $cache = Cache::store();
        $store = $cache->getStore();
        $key = $this->key($user, $token);

        // Repository::add() falls back to a non-atomic get/put on stores that
        // do not provide add(). ArrayStore is safe only within its process.
        if ($store instanceof FailoverStore || (! method_exists($store, 'add') && ! ($store instanceof ArrayStore))) {
            throw new LogicException('Magic links require a single cache store that supports atomic add.');
        }

        // The atomic marker outlives the token even if a worker stalls or dies
        // before deleting it. Re-check the token after claiming it so a worker
        // paused longer than the marker's lifetime cannot use an expired token.
        if ($cache->get($key) !== true
            || ! $cache->add("{$key}:consumed", true, now()->addMinutes(self::EXPIRY_MINUTES + 1))) {
            return false;
        }

        // This is intentionally a new read after the atomic claim, not the
        // value read before it; the token may have expired in the meantime.
        /** @var mixed $currentToken */
        $currentToken = $cache->get($key);
        if ($currentToken !== true) {
            return false;
        }

        $cache->forget($key);

        return true;
    }

    private function key(User $user, string $token): string
    {
        return "magic_link:{$user->id}:{$token}";
    }
}
