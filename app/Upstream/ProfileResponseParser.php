<?php

namespace App\Upstream;

/**
 * Validates a 2xx upstream body. Two shapes are accepted:
 *   old: {"revision": 10, "likes": 120000, ...}
 *   new: {"revision": 11, "profile": {"likes": 121000, ...}}
 *
 * Rules:
 *  - `likes` must be PRESENT. A missing/null likes is invalid, never 0.
 *  - An explicit 0 is valid. Negative, float, bool, array, non-numeric text are invalid.
 *    Digit-only strings ("121000") are accepted as numeric.
 *  - If a `profile` object exists, likes is read from it ONLY (no silent fallback to a
 *    stray top-level value, which would hide a partially-changed contract).
 *  - `revision` must be a positive integer: it is the ordering key for every write.
 */
class ProfileResponseParser
{
    /** @throws InvalidProfileResponse */
    public function parse(string $body, bool $requireRevision = true): ParsedProfile
    {
        $json = json_decode($body, true);

        if (! is_array($json) || array_is_list($json)) {
            throw new InvalidProfileResponse('body is not a JSON object');
        }

        $revision = null;
        if ($requireRevision || array_key_exists('revision', $json)) {
            $revision = $this->integer($json, 'revision', 'revision');
            if ($revision < 1) {
                throw new InvalidProfileResponse('revision must be >= 1');
            }
        }

        $source = $json;
        $where = 'likes';
        if (array_key_exists('profile', $json)) {
            if (! is_array($json['profile']) || array_is_list($json['profile'])) {
                throw new InvalidProfileResponse('profile is not an object');
            }
            $source = $json['profile'];
            $where = 'profile.likes';
        }

        // Accept standard `likes` or OnlyFans's native `favoritedCount` (never defaulted if missing).
        $likesKey = array_key_exists('likes', $source)
            ? 'likes'
            : (array_key_exists('favoritedCount', $source) ? 'favoritedCount' : 'likes');
        $likesLabel = $likesKey === 'likes' ? $where : (str_starts_with($where, 'profile.') ? 'profile.favoritedCount' : 'favoritedCount');
        $likes = $this->integer($source, $likesKey, $likesLabel);

        return new ParsedProfile(
            likes: $likes,
            revision: $revision,
            name: $this->optionalString($source, ['name'], 255),
            payload: $source,
            about: $this->optionalString($source, ['about', 'bio'], 4000),
            avatar: $this->optionalString($source, ['avatar', 'avatar_url'], 500),
            header: $this->optionalString($source, ['header', 'header_url'], 500),
            postsCount: $this->optionalNonNegativeInt($source, ['posts_count', 'postsCount']),
            photosCount: $this->optionalNonNegativeInt($source, ['photos_count', 'photosCount']),
            videosCount: $this->optionalNonNegativeInt($source, ['videos_count', 'videosCount']),
            subscribePrice: $this->optionalNonNegativeFloat($source, ['subscribe_price', 'subscribePrice']),
            isVerified: $this->optionalBool($source, ['is_verified', 'isVerified']),
            location: $this->optionalString($source, ['location'], 255),
            website: $this->optionalString($source, ['website'], 500),
        );
    }

    private function optionalString(array $source, array $keys, int $maxLength): ?string
    {
        foreach ($keys as $key) {
            if (isset($source[$key]) && is_string($source[$key])) {
                return mb_substr($source[$key], 0, $maxLength);
            }
        }

        return null;
    }

    private function optionalNonNegativeInt(array $source, array $keys): ?int
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $source) || $source[$key] === null) {
                continue;
            }
            $value = $source[$key];
            if (is_string($value) && preg_match('/^\d{1,18}$/', $value)) {
                $value = (int) $value;
            }
            if (is_int($value) && $value >= 0) {
                return $value;
            }
        }

        return null;
    }

    private function optionalNonNegativeFloat(array $source, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $source) || $source[$key] === null) {
                continue;
            }
            $value = $source[$key];
            if ((is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) && (float) $value >= 0) {
                return round((float) $value, 2);
            }
        }

        return null;
    }

    private function optionalBool(array $source, array $keys): ?bool
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $source) && is_bool($source[$key])) {
                return $source[$key];
            }
        }

        return null;
    }

    private function integer(array $source, string $key, string $label): int
    {
        if (! array_key_exists($key, $source)) {
            throw new InvalidProfileResponse("$label is missing");
        }

        $value = $source[$key];

        if (is_string($value) && preg_match('/^\d{1,18}$/', $value)) {
            $value = (int) $value;
        }

        if (! is_int($value)) {
            throw new InvalidProfileResponse("$label is not an integer");
        }

        if ($value < 0) {
            throw new InvalidProfileResponse("$label is negative");
        }

        return $value;
    }
}
