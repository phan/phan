<?php

use App\Models\Account;
use App\Models\Order;

/**
 * An object that is not a model, with the same doc comment
 *
 * @property int $count
 */
final class NotAModel
{
    /** @param mixed $value */
    public function __set(string $name, $value): void
    {
    }

    public function __get(string $name): mixed
    {
        return null;
    }
}

/**
 * Writes to the attributes of a model: Eloquent's setAttribute() stores scalars and null, and converts dates,
 * so a value of another scalar type than the declared column type is not reported
 */
function attribute_writes(Account $account, Order $order, NotAModel $other, bool $flag, ?string $maybe): void
{
    $account->count = '3';
    $account->active = $flag;
    $account->active = $maybe;
    $account->published_at = time();
    $account->published_at = '2026-01-01 00:00:00';
    $account->write_only = '1';
    // A cast or a set mutator converts any value
    $account->options = ['dark' => true];
    $account->nickname = ['first', 'last'];
    $order->meta = ['a' => 1];
    // Reads keep the declared type
    $count = $account->count;                        '@phan-debug-var $count';

    // Still reported: an array or an object of another class without a cast or mutator, a real property, a class that is not a model
    $account->count = ['x'];
    $account->count = new \stdClass();
    $order->total = [1, 2];
    $account->real_count = '3';
    $other->count = '3';
}
