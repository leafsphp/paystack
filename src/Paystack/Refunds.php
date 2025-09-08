<?php

namespace Leaf\Billing\Paystack;

/**
 * PayStack Refunds
 * ----
 * API wrapper for PayStack Refunds API
 */
class Refunds
{
    protected $client;

    public function __construct($client)
    {
        $this->client = $client;
    }

    /**
     * Create a new paystack refund
     */
    public function create(array $params): Refund
    {
        $response = $this->client->post('/refund', [
            'body' => json_encode($params)
        ]);

        $refund = json_decode($response->getBody(), true);
        $refund = $refund['data'];

        $refund['transaction'] = (is_numeric($refund['transaction']))
            ? (new Transactions($this->client))->get($refund['transaction'])
            : new Transaction($refund['transaction']);

        return new Refund($refund);
    }

    /**
     * Get all paystack refunds
     */
    public function all(): array
    {
        $response = $this->client->get('/refund');

        $refunds = json_decode($response->getBody(), true);

        return array_map(function ($refund) {
            return new Refund($refund);
        }, $refunds['data']);
    }

    /**
     * Get a paystack refund by id
     */
    public function get($id): Refund
    {
        $response = $this->client->get("/refund/$id");

        $refund = json_decode($response->getBody(), true);

        return new Refund($refund['data']);
    }

    public function toArray()
    {
        return array_map(function ($transaction) {
            return $transaction->toArray();
        }, $this->all());
    }
}
