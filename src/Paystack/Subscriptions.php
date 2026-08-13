<?php

namespace Leaf\Billing\Paystack;

/**
 * PayStack Subscriptions
 * ----
 * API wrapper for PayStack Subscriptions API
 */
class Subscriptions
{
    protected $client;

    public function __construct($client)
    {
        $this->client = $client;
    }

    /**
     * Create a new paystack subscriptions
     */
    public function create(array $params): Subscription
    {
        $response = $this->client->post('/subscription', [
            'body' => json_encode($params)
        ]);

        $subscriptions = json_decode($response->getBody(), true);

        return new Subscription($subscriptions['data']);
    }

    /**
     * Get all paystack subscriptions
     */
    public function all(): array
    {
        $response = $this->client->get('/subscription');

        $subscriptions = json_decode($response->getBody(), true);

        return array_map(function ($subscription) {
            return new Subscription($subscription);
        }, $subscriptions['data']);
    }

    /**
     * Get a paystack subscription by id
     */
    public function get($id): Subscription
    {
        $response = $this->client->get("/subscription/$id");

        $subscription = json_decode($response->getBody(), true);

        return new Subscription($subscription['data']);
    }

    /**
     * Update a paystack subscription
     */
    public function update($id, array $params): Subscription
    {
        $response = $this->client->put("/subscription/$id", [
            'body' => json_encode($params)
        ]);

        $subscription = json_decode($response->getBody(), true);

        return new Subscription($subscription['data']);
    }

    /**
     * Disable a paystack subscription. Paystack stops future renewals;
     * the customer keeps access until the current period ends.
     *
     * @param string $code The subscription code
     * @param string $emailToken The subscription's email_token
     */
    public function cancel($code, ?string $emailToken = null): bool
    {
        $emailToken ??= $this->get($code)->email_token;

        $response = $this->client->post('/subscription/disable', [
            'body' => json_encode([
                'code' => $code,
                'token' => $emailToken,
            ]),
        ]);

        $subscription = json_decode($response->getBody(), true);

        return $subscription['status'];
    }

    /**
     * Re-enable a disabled paystack subscription
     *
     * @param string $code The subscription code
     * @param string $emailToken The subscription's email_token
     */
    public function enable($code, ?string $emailToken = null): bool
    {
        $emailToken ??= $this->get($code)->email_token;

        $response = $this->client->post('/subscription/enable', [
            'body' => json_encode([
                'code' => $code,
                'token' => $emailToken,
            ]),
        ]);

        $subscription = json_decode($response->getBody(), true);

        return $subscription['status'];
    }

    /**
     * Get a link to paystack's hosted subscription management page
     * for a subscription (update card, cancel, ...)
     *
     * @param string $code The subscription code
     */
    public function manageLink($code): ?string
    {
        $response = $this->client->get("/subscription/$code/manage/link");

        $data = json_decode($response->getBody(), true);

        return $data['data']['link'] ?? null;
    }

    public function toArray()
    {
        return array_map(function ($subscription) {
            return $subscription->toArray();
        }, $this->all());
    }
}
