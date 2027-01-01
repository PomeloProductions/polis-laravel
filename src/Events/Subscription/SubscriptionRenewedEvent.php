<?php

declare(strict_types=1);

namespace Polis\Events\Subscription;

use Polis\Console\Commands\ChargeRenewal;
use Polis\Models\Subscription\Subscription;

/**
 * Class SubscriptionRenewedEvent
 *
 * Child-app hook fired by {@see ChargeRenewal} at the
 * end of a successful recurring charge (after the renewal_receipt email).
 * Consumer apps opt in with their own listener to react to a renewal without
 * owning the ChargeRenewal command — carrying both the pre-update subscription
 * and the updated record returned by the repository.
 */
class SubscriptionRenewedEvent
{
    /**
     * @var Subscription
     */
    private $subscription;

    /**
     * @var Subscription
     */
    private $updatedSubscription;

    /**
     * SubscriptionRenewedEvent constructor.
     */
    public function __construct(Subscription $subscription, Subscription $updatedSubscription)
    {
        $this->subscription = $subscription;
        $this->updatedSubscription = $updatedSubscription;
    }

    public function getSubscription(): Subscription
    {
        return $this->subscription;
    }

    public function getUpdatedSubscription(): Subscription
    {
        return $this->updatedSubscription;
    }
}
