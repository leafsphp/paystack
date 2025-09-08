<?php

namespace Leaf\Billing\Paystack;

/**
 * PayStack Refund
 * ----
 * API wrapper for PayStack Refund API
 */
class Refund
{
    public Transaction $transaction;
    public $integration;
    public $deducted_amount;
    public $channel;
    public $currency;
    public $amount;
    public $fully_deducted;
    public $refunded_by;
    public $expected_at;
    public $merchant_note;
    public $customer_note;
    public $id;
    public $status;
    public $createdAt;
    public $updatedAt;

    public function __construct(array $refund)
    {
        $this->transaction = $refund['transaction'];
        $this->integration = $refund['integration'];
        $this->deducted_amount = $refund['deducted_amount'];
        $this->channel = $refund['channel'];
        $this->currency = $refund['currency'];
        $this->amount = $refund['amount'];
        $this->fully_deducted = $refund['fully_deducted'];
        $this->refunded_by = $refund['refunded_by'];
        $this->expected_at = $refund['expected_at'];
        $this->merchant_note = $refund['merchant_note'];
        $this->customer_note = $refund['customer_note'];
        $this->id = $refund['id'];
        $this->status = $refund['status'];
        $this->createdAt = $refund['createdAt'];
        $this->updatedAt = $refund['updatedAt'];
    }

    /**
     * Refund initiated?
     * @return bool
     */
    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Refund received by bank?
     * @return bool
     */
    public function isProcessing(): bool
    {
        return $this->status === 'processing';
    }

    /**
     * Refund successful?
     * @return bool
     */
    public function isSuccessful(): bool
    {
        return $this->status === 'success';
    }

    /**
     * Refund failed?
     * @return bool
     */
    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function toArray()
    {
        return [
            'id' => $this->id,
            'transaction' => $this->transaction->toArray(),
            'integration' => $this->integration,
            'deducted_amount' => $this->deducted_amount,
            'channel' => $this->channel,
            'currency' => $this->currency,
            'amount' => $this->amount,
            'fully_deducted' => $this->fully_deducted,
            'refunded_by' => $this->refunded_by,
            'expected_at' => $this->expected_at,
            'merchant_note' => $this->merchant_note,
            'customer_note' => $this->customer_note,
            'status' => $this->status,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
