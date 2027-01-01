<?php

declare(strict_types=1);

namespace Polis\Events\Subscription;

use Polis\Console\Commands\ChargeRenewal;
use Polis\Models\Subscription\Subscription;

/**
 * Class SubscriptionRenewalFailedEvent
 *
 * Child-app hook fired by {@see ChargeRenewal} when a
 * recurring charge fails (after the renewal_failure email is sent). Consumer
 * apps opt in with their own listener to react to a failed renewal without
 * owning the ChargeRenewal command — carrying the subscription and the
 * human-readable failure reason.
 */
class SubscriptionRenewalFailedEvent
{
    /**
     * @var Subscription
     */
    private $subscription;

    /**
     * @var string
     */
    private $reason;

    /**
     * SubscriptionRenewalFailedEvent constructor.
     */
    public function __construct(Subscription $subscription, string $reason)
    {
        $this->subscription = $subscription;
        $this->reason = $reason;
    }

    public function getSubscription(): Subscription
    {
        return $this->subscription;
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
