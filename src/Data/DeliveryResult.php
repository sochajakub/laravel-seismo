<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class DeliveryResult
{
    public function __construct(
        public DeliveryStatus $status,
        public ?int $httpStatus = null,
        public ?string $error = null,
    ) {}

    public static function success(int $httpStatus = 202): self
    {
        return new self(DeliveryStatus::Success, $httpStatus);
    }

    public static function retryable(?int $httpStatus = null, ?string $error = null): self
    {
        return new self(DeliveryStatus::RetryableFailure, $httpStatus, $error);
    }

    public static function permanent(int $httpStatus, ?string $error = null): self
    {
        return new self(DeliveryStatus::PermanentFailure, $httpStatus, $error);
    }

    public function isSuccess(): bool
    {
        return $this->status === DeliveryStatus::Success;
    }

    public function isRetryable(): bool
    {
        return $this->status === DeliveryStatus::RetryableFailure;
    }

    public function isPermanent(): bool
    {
        return $this->status === DeliveryStatus::PermanentFailure;
    }
}
