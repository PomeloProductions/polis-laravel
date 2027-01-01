<?php

declare(strict_types=1);

namespace Polis\Events\Subscription;

use Polis\Console\Commands\ChargeRenewal;
use Polis\Models\Subscription\Subscription;

/**
 * Class SubscriptionExpiredEvent
 *
 * Child-app hook fired by {@see ChargeRenewal} when a
 * non-recurring membership lapses (after the membership_expired email is sent).
 * Consumer apps opt in with their own listener to react to an expiration
 * without owning the ChargeRenewal command — carrying the expired subscription.
 */
class SubscriptionExpiredEvent
{
    /**
     * @var Subscription
     */
    private $subscription;

    /**
     * SubscriptionExpiredEvent constructor.
     */
    public function __construct(Subscription $subscription)
    {
        $this->subscription = $subscription;
    }

    public function getSubscription(): Subscription
    {
        return $this->subscription;
    }
}
