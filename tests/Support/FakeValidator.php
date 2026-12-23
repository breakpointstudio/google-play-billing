<?php

declare(strict_types=1);

namespace Breakpoint\GooglePlay\Tests\Support;

use Breakpoint\GooglePlay\Responses\SubscriptionV2Response;
use Breakpoint\GooglePlay\Validator;
use Google\Service\Exception as GoogleServiceException;

class FakeValidator extends Validator
{
    public int $subscriptionCalls = 0;

    /** Records what the controller passed, so a test can prove the fetch is token-only. */
    public ?string $lastProductId = null;

    public ?string $lastPurchaseToken = null;

    /**
     * @param  int  $failuresBeforeSuccess  how many times to throw before returning the response
     * @param  int  $failureCode  the HTTP status the thrown Google exception carries
     * @param  list<int>|null  $failureCodes  per-call statuses, in order; overrides the two failure arguments
     */
    public function __construct(
        private ?SubscriptionV2Response $response,
        private int $failuresBeforeSuccess = 0,
        private int $failureCode = 503,
        private ?array $failureCodes = null,
    ) {}

    public function setProductId(string $productId): static
    {
        $this->lastProductId = $productId;

        return $this;
    }

    public function setPurchaseToken(string $purchaseToken): static
    {
        $this->lastPurchaseToken = $purchaseToken;

        return $this;
    }

    public function validateSubscriptionV2(): SubscriptionV2Response
    {
        $this->subscriptionCalls++;

        if ($this->failureCodes !== null && isset($this->failureCodes[$this->subscriptionCalls - 1])) {
            $this->throwFor($this->failureCodes[$this->subscriptionCalls - 1]);
        }

        if ($this->failureCodes === null && ($this->subscriptionCalls <= $this->failuresBeforeSuccess || $this->response === null)) {
            $this->throwFor($this->failureCode);
        }

        if ($this->response === null) {
            $this->throwFor($this->failureCode);
        }

        return $this->response;
    }

    private function throwFor(int $code): never
    {
        $errors = $code === 410 ? [['domain' => 'global', 'reason' => 'purchaseTokenNoLongerValid', 'message' => 'gone']] : [];

        throw new GoogleServiceException('Service unavailable', $code, null, $errors);
    }
}
