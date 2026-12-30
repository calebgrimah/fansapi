<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->timestamps();
        });

        Schema::create('profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained();
            // The unique index is what makes duplicate/concurrent creation safe.
            $t->string('username')->unique();
            $t->string('name')->nullable();
            $t->text('about')->nullable();
            $t->string('avatar', 500)->nullable();
            $t->string('header', 500)->nullable();
            $t->unsignedBigInteger('likes')->nullable();       // last VALID value, never defaulted
            $t->unsignedBigInteger('posts_count')->nullable();
            $t->unsignedBigInteger('photos_count')->nullable();
            $t->unsignedBigInteger('videos_count')->nullable();
            $t->decimal('subscribe_price', 8, 2)->nullable();
            $t->boolean('is_verified')->nullable();
            $t->string('location')->nullable();
            $t->string('website', 500)->nullable();
            $t->unsignedBigInteger('revision')->default(0);    // last ACCEPTED upstream revision
            $t->timestamp('last_fetched_at', 6)->nullable();   // monotonic fetch-start fence when upstream omits revision
            $t->jsonb('payload')->nullable();                  // last accepted profile document

            // Three separate stories, never overwritten by each other:
            $t->timestamp('last_attempt_at')->nullable();      // any attempt, any outcome
            $t->string('last_attempt_status')->nullable();
            $t->timestamp('last_success_at')->nullable();      // last VALIDATED refresh
            $t->timestamp('last_failure_at')->nullable();      // last failure + details
            $t->string('last_failure_reason', 500)->nullable();
            $t->unsignedInteger('consecutive_failures')->default(0);

            $t->timestamp('next_refresh_at')->nullable()->index();
            $t->timestamp('refresh_queued_at')->nullable()->index();    // claim: a job is pending/running
            $t->timestamps();
            $t->index('account_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX profiles_due_unclaimed_idx ON profiles (next_refresh_at) WHERE refresh_queued_at IS NULL');
        }

        Schema::create('refresh_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $t->foreignId('account_id');
            $t->string('job_uuid')->nullable()->index();
            $t->unsignedInteger('attempt_no')->default(1);
            $t->string('outcome');
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->string('error', 500)->nullable();
            $t->unsignedBigInteger('revision')->nullable();    // revision in the response
            $t->unsignedBigInteger('likes')->nullable();       // likes accepted/written (if any)
            $t->unsignedInteger('duration_ms')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['profile_id', 'created_at']);
            $t->index(['account_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
        Schema::dropIfExists('profiles');
        Schema::dropIfExists('accounts');
    }
};
