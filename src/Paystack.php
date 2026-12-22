<?php

namespace Leaf\Billing;

use Leaf\Billing\Paystack\Provider;

/**
 * Leaf Billing PayStack
 * -----------
 * PayStack provider for Leaf Billing
 */
class Paystack implements BillingProvider
{
    /**
     * Config for billing
     */
    protected $config = [];

    /**
     * PayStack provider
     */
    protected Provider $provider;

    /**
     * PayStack product
     */
    protected string $product;

    /**
     * PayStack plans/tiers
     */
    protected $tiers = [];

    /**
     * Errors caught during operations
     */
    protected array $errors = [];

    public function __construct($billingSettings = [])
    {
        $this->config = $billingSettings;
        $this->provider = new Provider($billingSettings['connection'] ?? []);

        if (storage()->exists(StoragePath('billing/paystack.json'))) {
            $provider = storage()->read(StoragePath('billing/paystack.json'));
            $provider = json_decode($provider, true);

            $this->product = $provider['product'];
            $this->tiers = $provider['tiers'];
        }
    }

    public function initialize(): bool
    {
        if (storage()->exists(StoragePath('billing/paystack.json'))) {
            $provider = storage()->read(StoragePath('billing/paystack.json'));
            $provider = json_decode($provider, true);

            $this->product = $provider['product'];
            $this->tiers = $provider['tiers'];
        } else {
            // paystack doesn't use products for tiered pricing so we'll hardcode it
            $this->product = 'Leaf Billing ' . _env('APP_NAME', '') . ' ' . time();
        }

        try {
            $this->initTiers($this->config['tiers']);
        } catch (\Throwable $th) {
            return false;
        }

        return storage()->createFile(StoragePath('billing/paystack.json'), json_encode([
            'product' => $this->product,
            'tiers' => $this->tiers,
        ]), ['recursive' => true]);

    }

    protected function initTiers($billingSettings)
    {
        foreach ($billingSettings['tiers'] as $tier) {
            $plan = [
                'name' => $tier['name'],
                'description' => $tier['description'],
                'currency' => strtoupper($billingSettings['currency.name']),
                'send_invoices' => $tier['send_invoices'] ?? false,
                'send_sms' => $tier['send_sms'] ?? false,
            ];

            if ($tier['price'] ?? null) {
                // $payStackPlan = $this->provider->plans()->create(array_merge($plan, [
                //     'amount' => $tier['price'] * 100,
                // ]));

                // $this->tiers[$payStackPlan->plan_code] = (new Tier($payStackPlan->plan_code, $tier))->toArray();
            } else {
                if ($tier['price.daily'] ?? null) {
                    $payStackPlan = $this->provider->plans()->create(array_merge($plan, [
                        'name' => $plan['name'] . ' (Daily)',
                        'amount' => static::minorUnits($tier['price.daily']),
                        'interval' => 'daily',
                    ]));

                    $this->tiers[$payStackPlan->plan_code] = (new Tier($payStackPlan->plan_code, array_merge($tier, [
                        'type' => 'daily',
                        'currency' => $payStackPlan->currency,
                    ])))->toArray();
                }

                if ($tier['price.weekly'] ?? null) {
                    $payStackPlan = $this->provider->plans()->create(array_merge($plan, [
                        'name' => $plan['name'] . ' (Weekly)',
                        'amount' => static::minorUnits($tier['price.weekly']),
                        'interval' => 'weekly',
                    ]));

                    $this->tiers[$payStackPlan->plan_code] = (new Tier($payStackPlan->plan_code, array_merge($tier, [
                        'type' => 'weekly',
                        'currency' => $payStackPlan->currency,
                    ])))->toArray();
                }

                if ($tier['price.monthly'] ?? null) {
                    $payStackPlan = $this->provider->plans()->create(array_merge($plan, [
                        'name' => $plan['name'] . ' (Monthly)',
                        'amount' => static::minorUnits($tier['price.monthly']),
                        'interval' => 'monthly',
                    ]));

                    $this->tiers[$payStackPlan->plan_code] = (new Tier($payStackPlan->plan_code, array_merge($tier, [
                        'type' => 'monthly',
                        'currency' => $payStackPlan->currency,
                    ])))->toArray();
                }

                if ($tier['price.yearly'] ?? null) {
                    $payStackPlan = $this->provider->plans()->create(array_merge($plan, [
                        'name' => $plan['name'] . ' (Yearly)',
                        'amount' => static::minorUnits($tier['price.yearly']),
                        'interval' => 'annually',
                    ]));

                    $this->tiers[$payStackPlan->plan_code] = (new Tier($payStackPlan->plan_code, array_merge($tier, [
                        'type' => 'yearly',
                        'currency' => $payStackPlan->currency,
                    ])))->toArray();
                }
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function customer(): ?Customer
    {
        try {
            return new Customer(
                $this->provider->customers()->get(auth()->user()->billing_id)
            );
            // return $this->provider->customers->retrieve(auth()->user()->billing_id);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * @inheritDoc
     */
    public function updateCustomer(string $customerId): void
    {
        if (auth()->user()->billing_id === $customerId) {
            return;
        }

        db()
            ->update(\Leaf\Auth\Config::get('db.table'))
            ->params(['billing_id' => $customerId])
            ->where(\Leaf\Auth\Config::get('id.key'), auth()->user()->id)
            ->execute();
    }

    /**
     * @inheritDoc
     */
    public function createCustomer(?array $data = null): bool
    {
        if ($customer = $this->customer()) {
            return true;
        }

        if (!$data) {
            $data = auth()->user();
        }

        try {
            $customer = $this->provider->customers()->create([
                'name' => $data['name'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'metadata' => [
                    'user_id' => auth()->user()->id,
                ],
            ]);

            $this->updateCustomer($customer->id);

            return true;
        } catch (\Throwable $th) {
            return false;
        }
    }

    /**
     * @inheritDoc
     */
    public function charge(array $data): Session
    {
        if (!isset($data['items'])) {
            unset($data['metadata']['items']);
        }

        return new Session(
            $this->provider->transactions()->create(
                array_merge([
                    'email' => $data['customer'] ?? null,
                    'amount' => $data['amount'],
                    'metadata' => $data['metadata'] ?? [],
                    'callback_url' => $data['url'] ?? (request()->getUrl() . $this->config['urls']['success']) ?? null,
                ], $data['_paystack'] ?? [])
            )
        );
    }

    /**
     * @inheritDoc
     */
    public function subscribe(array $data): Session
    {
        $user = auth()->user();

        $tier = ($data['id'] ?? null) ? $this->tiers[$data['id']] : array_values(array_filter($this->tiers, function ($tier) use ($data) {
            return $tier['name'] === $data['name'];
        }))[0];

        // Paystack has no card-less trials: passing a future start_date on
        // the subscription requires an existing authorization, so trials are
        // tracked locally and the first charge happens at checkout.
        $trialEnd = ($tier['trialDays'] ?? null)
            ? tick()->add($tier['trialDays'], 'days')->toTimestamp()
            : null;

        $paystackData = [
            'customer' => $user->email,
            'amount' => $tier['amount'] ?? 0,
            'metadata' => array_merge([
                'tier' => $tier['name'],
                'tier_id' => $tier['id'],
                'user' => $user->id,
            ], $data['metadata'] ?? []),
            'url' => $data['urls']['success'] ?? null,
            // initializing a transaction with a plan makes paystack create
            // the subscription automatically once the charge succeeds
            '_paystack' => [
                'plan' => $tier['id'],
            ],
        ];

        $session = $this->charge($paystackData);

        // a returning customer whose old subscription is cancelled gets a
        // fresh row — only reuse a row for an in-flight or live subscription
        $subscription = auth()->user()->subscriptions()
            ->where('status', '!=', Subscription::STATUS_CANCELLED)
            ->first();

        if (!$subscription) {
            $originalTimeStampsConfig = \Leaf\Auth\Config::get('timestamps');

            \Leaf\Auth\Config::set(['timestamps' => false]);

            $subscription = auth()->user()->subscriptions()->create([
                'name' => $tier['name'],
                'plan_id' => $tier['id'],
                'payment_session_id' => $session->id,
                'status' => Subscription::STATUS_INCOMPLETE,
                'start_date' => tick()->format('YYYY-MM-DD HH:mm:ss'),
                'end_date' => tick()->add(1, rtrim($tier['billingPeriod'], 'ly'))->format('YYYY-MM-DD HH:mm:ss'),
                'trial_ends_at' => $trialEnd ? tick()->add($tier['trialDays'] + 1, 'days')->format('YYYY-MM-DD HH:mm:ss') : null,
            ]);

            \Leaf\Auth\Config::set(['timestamps' => $originalTimeStampsConfig]);
        }

        return $session;
    }

    /**
     * @inheritDoc
     */
    public function changeSubscription(array $data): bool
    {
        $user = auth()->user();

        $tier = ($data['id'] ?? null) ? $this->tiers[$data['id']] : array_values(array_filter($this->tiers, function ($tier) use ($data) {
            return $tier['name'] === $data['name'];
        }))[0];

        // Paystack can't swap a plan in place: the old subscription is
        // disabled and a new one is created on the new plan, reusing the
        // customer's existing card authorization
        try {
            $oldSubscription = $this->provider->subscriptions()->get($user->subscription()['subscription_id']);

            $this->provider->subscriptions()->cancel(
                $oldSubscription->subscription_code,
                $oldSubscription->email_token
            );

            $newSubscription = $this->provider->subscriptions()->create([
                'customer' => $oldSubscription->customer['customer_code'] ?? $user->email,
                'plan' => $tier['id'],
            ]);
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();
            return false;
        }

        db()
            ->update('subscriptions')
            ->params([
                'name' => $tier['name'],
                'plan_id' => $tier['id'],
                'subscription_id' => $newSubscription->id,
            ])
            ->where('subscription_id', $user->subscription()['subscription_id'])
            ->execute();

        return true;
    }

    /**
     * @deprecated Use changeSubscription instead
     */
    public function changeSubcription(array $data): bool
    {
        return $this->changeSubscription($data);
    }

    /**
     * @inheritDoc
     *
     * Note: Paystack always cancels at period end — disabling a subscription
     * stops future renewals but access runs until the paid-for period ends.
     * $atPeriodEnd = false only affects your local records via webhooks.
     */
    public function cancelSubscription(string $id, bool $atPeriodEnd = true): bool
    {
        $user = auth()->user();

        if (!$user->subscription()) {
            return true;
        }

        try {
            $subscription = $this->provider->subscriptions()->get($id);

            $this->provider->subscriptions()->cancel(
                $subscription->subscription_code,
                $subscription->email_token
            );
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();
            return false;
        }

        return true;
    }

    /**
     * @inheritDoc
     */
    public function resumeSubscription(string $id): bool
    {
        try {
            $subscription = $this->provider->subscriptions()->get($id);

            $this->provider->subscriptions()->enable(
                $subscription->subscription_code,
                $subscription->email_token
            );
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();
            return false;
        }

        return true;
    }

    /**
     * @inheritDoc
     */
    public function portal(?string $returnUrl = null): ?string
    {
        $subscription = auth()->user()->subscription();

        if (!$subscription || !($subscription['subscription_id'] ?? null)) {
            return null;
        }

        try {
            $providerSubscription = $this->provider->subscriptions()->get($subscription['subscription_id']);

            return $this->provider->subscriptions()->manageLink($providerSubscription->subscription_code);
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();
            return null;
        }
    }

    /**
     * @inheritDoc
     */
    public function session(string $id): ?Session
    {
        try {
            return new Session(
                $this->provider->transactions()->getByReference($id)
            );
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * @inheritDoc
     */
    public function webhook(): Event
    {
        $payload = (string) @file_get_contents('php://input');

        $headers = [
            'paystack-signature' => $_SERVER['HTTP_PAYSTACK_SIGNATURE'] ?? null,
            'x-paystack-signature' => $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? null,
        ];

        if (!static::verifyWebhook($payload, $headers, $this->config['connection'] ?? [])) {
            return response()->exit('Invalid signature', 400);
        }

        // read the event from the bytes that were just verified
        $event = json_decode($payload, true);

        if (!is_array($event) || !isset($event['event'])) {
            return response()->exit('Invalid payload', 400);
        }

        return new Event([
            'type' => $event['event'],
            // normalized to stripe's data.object shape so Event helpers
            // (subscription, user, tier, ...) work across providers
            'data' => ['object' => $event['data'] ?? []],
            'id' => $event['id'] ?? ($event['data']['id'] ?? null),
            'created' => $event['data']['created_at'] ?? null,
            'customer' => $event['data']['customer'] ?? null,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function callback(): ?Session
    {
        return $this->session(request()->get('txref') ?? request()->get('reference'));
    }

    /**
     * @inheritDoc
     */
    public function tiers(?string $billingPeriod = null): array
    {
        if (!$billingPeriod) {
            return $this->tiers;
        }

        return array_filter($this->tiers, function ($tier) use ($billingPeriod) {
            return $tier['billingPeriod'] === $billingPeriod;
        });
    }

    /**
     * @inheritDoc
     */
    public function tier(string $id): ?array
    {
        return $this->tiers[$id] ?? null;
    }

    /**
     * @inheritDoc
     */
    public function periods(): array
    {
        $populatedTiers = [];

        foreach ($this->tiers as $tier) {
            $populatedTiers[] = $tier['billingPeriod'];
        }

        return array_unique($populatedTiers);
    }

    /**
     * @inheritDoc
     */
    public function providerName(): string
    {
        return 'paystack';
    }

    /**
     * @inheritDoc
     */
    public function provider(): Provider
    {
        return $this->provider;
    }

    /**
     * How far a signed timestamp may be from the server's clock, in seconds
     */
    public const WEBHOOK_TOLERANCE = 300;

    /**
     * Check that a webhook was sent by Paystack.
     *
     * Paystack signs events in two ways. The current `Paystack-Signature`
     * header carries a timestamp and is signed with the webhook signing
     * secret (whsec_...). The older `x-paystack-signature` header is an HMAC
     * of the body made with the secret key. An event with no usable header,
     * or a connection with no secret set, is never accepted.
     *
     * @param string $payload The raw request body, before any parsing
     * @param array $headers The `paystack-signature` and `x-paystack-signature` header values
     * @param array $connection The paystack connection from the billing config
     * @param int|null $now The current time, for tests
     */
    public static function verifyWebhook(string $payload, array $headers, array $connection, ?int $now = null): bool
    {
        $webhookSecret = $connection['secrets.webhook'] ?? null;
        $signingSecret = (is_string($webhookSecret) && strpos($webhookSecret, 'whsec_') === 0) ? $webhookSecret : null;

        $signedHeader = $headers['paystack-signature'] ?? null;

        if ($signingSecret && is_string($signedHeader) && $signedHeader !== '') {
            return static::verifySignedHeader($payload, $signedHeader, $signingSecret, $now ?? time());
        }

        $signature = $headers['x-paystack-signature'] ?? null;

        if (!is_string($signature) || !preg_match('/^[0-9a-f]{128}$/', $signature)) {
            return false;
        }

        // the older header is signed with the secret key. Earlier versions
        // of this package read that key from `secrets.webhook`, so it is
        // still tried when it holds something other than a signing secret.
        $keys = [
            $connection['secrets.secretKey'] ?? null,
            $connection['secrets.apiKey'] ?? null,
            $signingSecret ? null : $webhookSecret,
        ];

        foreach ($keys as $key) {
            if (!is_string($key) || $key === '') {
                continue;
            }

            if (hash_equals(hash_hmac('sha512', $payload, $key), $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check a `Paystack-Signature` header: `t=<time>,v1=<key id>:<signature>`
     */
    protected static function verifySignedHeader(string $payload, string $header, string $secret, int $now): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            if ($pair[0] === 't') {
                if ($timestamp !== null || !preg_match('/^[0-9]{1,12}$/', $pair[1])) {
                    return false;
                }

                $timestamp = (int) $pair[1];
            }

            if ($pair[0] === 'v1') {
                $entry = explode(':', $pair[1], 2);

                if (count($entry) === 2) {
                    $signatures[] = $entry[1];
                }
            }
        }

        if ($timestamp === null || !$signatures) {
            return false;
        }

        if (abs($now - $timestamp) > static::WEBHOOK_TOLERANCE) {
            return false;
        }

        $expected = hash_hmac('sha512', $timestamp . '.' . $payload, $secret);

        foreach ($signatures as $signature) {
            if (preg_match('/^[0-9a-f]{128}$/', $signature) && hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turn a price into the smallest unit of its currency.
     * 19.99 * 100 is 1998.9999... as a float, so the result is rounded.
     */
    protected static function minorUnits($price): int
    {
        return (int) round(((float) $price) * 100);
    }

    /**
     * @inheritDoc
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
