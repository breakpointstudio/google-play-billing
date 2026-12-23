<?php

declare(strict_types=1);

namespace Breakpoint\GooglePlay\Http;

use Breakpoint\GooglePlay\Enums\NotificationType;
use Breakpoint\GooglePlay\Enums\OneTimeProductNotificationType;
use Breakpoint\GooglePlay\Enums\ProductType;
use Breakpoint\GooglePlay\Enums\RefundType;
use Breakpoint\GooglePlay\Events;
use Breakpoint\GooglePlay\GooglePlayManager;
use Breakpoint\GooglePlay\Responses\SubscriptionV2Response;
use Google\Service\Exception as GoogleServiceException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decodes the Pub/Sub push, re-fetches the purchase from Google, dispatches one typed event.
 * 401 unauthenticated, 422 malformed, 200 unmodelled or token gone (410), 503 re-fetch failed, 500 listener throws.
 */
class RtdnController
{
    protected ?string $goneReason = null;

    public function __invoke(Request $request, GooglePlayManager $manager, PushAuthenticator $auth): JsonResponse
    {
        if ($auth->enabled() && ! $auth->verify($request)) {
            return response()->json([], 401);
        }

        $envelope = $request->json()->all();
        $data = data_get($envelope, 'message.data');

        if (! is_string($data) || ! isset($envelope['subscription'])) {
            Log::warning('Google RTDN envelope was not a Pub/Sub push.');

            return response()->json([], 422);
        }

        $notification = json_decode((string) base64_decode($data, true), true);
        if (! is_array($notification)) {
            Log::warning('Google RTDN message.data was not decodable JSON.');

            return response()->json([], 422);
        }

        // 200, not 422: a 422 makes Pub/Sub redeliver this for the whole topic retention window, and
        // a notification for another package will never become deliverable.
        $packageName = (string) ($notification['packageName'] ?? '');
        if ($packageName !== $manager->packageName()) {
            Log::warning('Google RTDN for another package.', ['packageName' => $packageName]);

            return response()->json([], 200);
        }

        $messageId = data_get($envelope, 'message.messageId') ?? data_get($envelope, 'message.message_id');
        $messageId = is_scalar($messageId) ? (string) $messageId : null;

        if ($messageId !== null && ! $this->claim($messageId)) {
            Log::info('Google RTDN redelivery ignored.', ['messageId' => $messageId]);

            return response()->json([], 200);
        }

        // A delivery that failed must stay retryable, so the claim is released on 5xx and on throw.
        try {
            $response = $this->dispatchFor($notification, $packageName, $messageId, $manager);
        } catch (Throwable $e) {
            $this->release($messageId);

            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            $this->release($messageId);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $notification
     */
    protected function dispatchFor(array $notification, string $packageName, ?string $messageId, GooglePlayManager $manager): JsonResponse
    {
        if (is_array($notification['subscriptionNotification'] ?? null)) {
            return $this->subscription($notification, $packageName, $messageId, $manager);
        }

        if (is_array($notification['oneTimeProductNotification'] ?? null)) {
            return $this->oneTime($notification, $packageName, $messageId);
        }

        if (is_array($notification['voidedPurchaseNotification'] ?? null)) {
            $voided = $notification['voidedPurchaseNotification'];
            Event::dispatch(new Events\VoidedPurchase(
                $notification,
                $packageName,
                (string) ($voided['purchaseToken'] ?? ''),
                isset($voided['orderId']) ? (string) $voided['orderId'] : null,
                ProductType::tryFrom((int) ($voided['productType'] ?? 0)),
                RefundType::tryFrom((int) ($voided['refundType'] ?? 0)),
                $messageId,
            ));

            return response()->json([], 200);
        }

        if (is_array($notification['pendingRefundReviewNotification'] ?? null)) {
            $review = $notification['pendingRefundReviewNotification'];
            Event::dispatch(new Events\PendingRefundReview(
                $notification,
                $packageName,
                (string) ($review['pendingRefundToken'] ?? ''),
                isset($review['orderId']) ? (string) $review['orderId'] : null,
                isset($review['refundReason']) ? (int) $review['refundReason'] : null,
                isset($review['obfuscatedAccountId']) ? (string) $review['obfuscatedAccountId'] : null,
                isset($review['obfuscatedProfileId']) ? (string) $review['obfuscatedProfileId'] : null,
                $messageId,
            ));

            return response()->json([], 200);
        }

        if (is_array($notification['testNotification'] ?? null)) {
            Event::dispatch(new Events\TestNotification($notification, $packageName, $messageId));

            return response()->json([], 200);
        }

        Log::warning('Google RTDN of an unmodelled shape.', ['keys' => array_keys($notification)]);
        Event::dispatch(new Events\UnknownNotification($notification, $packageName, null, $messageId));

        return response()->json([], 200);
    }

    /**
     * @param  array<string, mixed>  $notification
     */
    protected function subscription(array $notification, string $packageName, ?string $messageId, GooglePlayManager $manager): JsonResponse
    {
        $inner = $notification['subscriptionNotification'];
        $rawType = (int) ($inner['notificationType'] ?? 0);
        $type = NotificationType::tryFrom($rawType);
        $purchaseToken = (string) ($inner['purchaseToken'] ?? '');
        $subscriptionId = (string) ($inner['subscriptionId'] ?? '');

        if ($type === null) {
            Log::warning('Google RTDN subscription type not modelled.', ['notificationType' => $rawType]);
            Event::dispatch(new Events\UnknownNotification($notification, $packageName, $rawType, $messageId));

            return response()->json([], 200);
        }

        $subscription = $this->fetchSubscription($manager, $purchaseToken);
        if ($subscription === false) {
            Log::warning('Google RTDN purchase token no longer valid; acknowledging.', [
                'notificationType' => $rawType,
                'subscriptionId' => $subscriptionId,
                'messageId' => $messageId,
                'reason' => $this->goneReason,
            ]);

            return response()->json([], 200);
        }

        if ($subscription === null) {
            return response()->json([], 503);
        }

        $event = self::SUBSCRIPTION_EVENTS[$type->value];
        Event::dispatch(new $event($notification, $packageName, $purchaseToken, $subscriptionId, $subscription, $type, $messageId));

        return response()->json([], 200);
    }

    /**
     * @param  array<string, mixed>  $notification
     */
    protected function oneTime(array $notification, string $packageName, ?string $messageId): JsonResponse
    {
        $inner = $notification['oneTimeProductNotification'];
        $rawType = (int) ($inner['notificationType'] ?? 0);
        $type = OneTimeProductNotificationType::tryFrom($rawType);

        if ($type === null) {
            Log::warning('Google RTDN one-time type not modelled.', ['notificationType' => $rawType]);
            Event::dispatch(new Events\UnknownNotification($notification, $packageName, $rawType, $messageId));

            return response()->json([], 200);
        }

        $event = $type === OneTimeProductNotificationType::PURCHASED
            ? Events\OneTimeProductPurchased::class
            : Events\OneTimeProductCanceled::class;

        Event::dispatch(new $event(
            $notification,
            $packageName,
            (string) ($inner['purchaseToken'] ?? ''),
            (string) ($inner['sku'] ?? ''),
            $type,
            $messageId,
        ));

        return response()->json([], 200);
    }

    /**
     * One attempt by default: a 503 hands the wait to Pub/Sub's backoff, not our ack deadline.
     * Returns false on 410 (token gone for good) so the caller acknowledges; Google's reason goes to $this->goneReason.
     */
    protected function fetchSubscription(GooglePlayManager $manager, string $purchaseToken): SubscriptionV2Response|false|null
    {
        $this->goneReason = null;
        $attempts = (int) config('google-play-billing.rtdn.retries', 1);
        $delay = (int) config('google-play-billing.rtdn.retry_delay', 0);

        for ($attempt = 1; $attempt <= max(1, $attempts); $attempt++) {
            try {
                return $manager->validator()
                    ->setPurchaseToken($purchaseToken)
                    ->validateSubscriptionV2();
            } catch (GoogleServiceException $e) {
                if ($e->getCode() === 410) {
                    $this->goneReason = $e->getErrors()[0]['reason'] ?? null;

                    return false;
                }

                Log::warning('Google RTDN re-fetch failed.', ['attempt' => $attempt, 'error' => $e->getMessage()]);
                if ($attempt < $attempts && $delay > 0) {
                    sleep($delay);
                }
            }
        }

        Log::error('Google RTDN re-fetch failed; asking Pub/Sub to redeliver.', [
            'attempts' => max(1, $attempts),
        ]);

        return null;
    }

    /**
     * @return bool true when this message has not been seen before
     */
    protected function claim(string $messageId): bool
    {
        return Cache::add($this->dedupeKey($messageId), true, (int) config('google-play-billing.rtdn.dedupe_ttl', 3600));
    }

    protected function release(?string $messageId): void
    {
        if ($messageId !== null) {
            Cache::forget($this->dedupeKey($messageId));
        }
    }

    protected function dedupeKey(string $messageId): string
    {
        return 'google_rtdn:'.$messageId;
    }

    private const SUBSCRIPTION_EVENTS = [
        1 => Events\SubscriptionRecovered::class,
        2 => Events\SubscriptionRenewed::class,
        3 => Events\SubscriptionCanceled::class,
        4 => Events\SubscriptionPurchased::class,
        5 => Events\SubscriptionOnHold::class,
        6 => Events\SubscriptionInGracePeriod::class,
        7 => Events\SubscriptionRestarted::class,
        8 => Events\SubscriptionPriceChangeConfirmed::class,
        9 => Events\SubscriptionDeferred::class,
        10 => Events\SubscriptionPaused::class,
        11 => Events\SubscriptionPauseScheduleChanged::class,
        12 => Events\SubscriptionRevoked::class,
        13 => Events\SubscriptionExpired::class,
        17 => Events\SubscriptionItemsChanged::class,
        18 => Events\SubscriptionCancellationScheduled::class,
        19 => Events\SubscriptionPriceChangeUpdated::class,
        20 => Events\SubscriptionPendingPurchaseCanceled::class,
        22 => Events\SubscriptionPriceStepUpConsentUpdated::class,
    ];
}
