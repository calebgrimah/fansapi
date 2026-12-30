<?php

namespace Tests\Unit;

use App\Upstream\InvalidProfileResponse;
use App\Upstream\ProfileResponseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProfileResponseParserTest extends TestCase
{
    private function fx(string $f): string
    {
        return file_get_contents(__DIR__.'/../fixtures/responses/'.$f);
    }

    public static function valid(): array
    {
        return [
            'old format r10' => ['old_format.json', 120000, 10],
            'old format r11' => ['old_format_r11.json', 121000, 11],
            'new format (profile.likes)' => ['new_format.json', 121000, 11],
            'explicit zero, old' => ['old_format_zero.json', 0, 12],
            'explicit zero, new' => ['new_format_zero.json', 0, 12],
        ];
    }

    #[DataProvider('valid')]
    public function test_valid_shapes(string $file, int $likes, int $revision): void
    {
        $p = (new ProfileResponseParser)->parse($this->fx($file));
        $this->assertSame($likes, $p->likes);
        $this->assertSame($revision, $p->revision);
    }

    public static function invalid(): array
    {
        return [
            'missing (old)' => ['missing_likes.json'],
            'missing (new)' => ['new_format_missing_likes.json'],
            'null' => ['null_likes.json'],
            'negative' => ['negative_likes.json'],
            'text' => ['text_likes.json'],
            'float' => ['float_likes.json'],
            'no revision' => ['missing_revision.json'],
            'html' => ['not_json.txt'],
            'empty body' => ['empty_500.txt'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_shapes_are_rejected_never_defaulted(string $file): void
    {
        $this->expectException(InvalidProfileResponse::class);
        (new ProfileResponseParser)->parse($this->fx($file));
    }

    public function test_numeric_string_ok_but_junk_strings_and_bools_are_not(): void
    {
        $parser = new ProfileResponseParser;
        $this->assertSame(5, $parser->parse('{"revision":1,"likes":"5"}')->likes);

        foreach (['"5x"', '"-5"', 'true', '[]', '{}', '"1.5"', '""'] as $bad) {
            try {
                $parser->parse('{"revision":1,"likes":'.$bad.'}');
                $this->fail("accepted likes=$bad");
            } catch (InvalidProfileResponse) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_profile_object_wins_and_there_is_no_fallback_to_top_level_likes(): void
    {
        $this->expectException(InvalidProfileResponse::class);
        (new ProfileResponseParser)->parse('{"revision":2,"likes":999,"profile":{"name":"x"}}');
    }

    public function test_full_profile_metadata_is_extracted_from_new_format(): void
    {
        $body = json_encode([
            'revision' => 15,
            'profile' => [
                'name' => 'Madison Ivy',
                'about' => 'Official profile',
                'avatar' => 'https://cdn.example/a.jpg',
                'header' => 'https://cdn.example/h.jpg',
                'likes' => 125000,
                'postsCount' => 420,
                'photosCount' => 310,
                'videosCount' => 110,
                'subscribePrice' => 9.99,
                'isVerified' => true,
                'location' => 'Los Angeles, CA',
                'website' => 'https://onlyfans.com/madison420ivy',
            ],
        ]);

        $p = (new ProfileResponseParser)->parse($body);

        $this->assertSame(125000, $p->likes);
        $this->assertSame(15, $p->revision);
        $this->assertSame('Madison Ivy', $p->name);
        $this->assertSame('Official profile', $p->about);
        $this->assertSame(420, $p->postsCount);
        $this->assertSame(310, $p->photosCount);
        $this->assertSame(110, $p->videosCount);
        $this->assertSame(9.99, $p->subscribePrice);
        $this->assertTrue($p->isVerified);
        $this->assertSame('Los Angeles, CA', $p->location);
    }
}
