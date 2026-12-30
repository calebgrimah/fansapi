<?php

namespace App\Upstream;

/** A response that passed validation. Only this type may reach the database. */
final readonly class ParsedProfile
{
    public function __construct(
        public int $likes,
        public ?int $revision,
        public ?string $name,
        public array $payload,
        public ?string $about = null,
        public ?string $avatar = null,
        public ?string $header = null,
        public ?int $postsCount = null,
        public ?int $photosCount = null,
        public ?int $videosCount = null,
        public ?float $subscribePrice = null,
        public ?bool $isVerified = null,
        public ?string $location = null,
        public ?string $website = null,
    ) {}
}
