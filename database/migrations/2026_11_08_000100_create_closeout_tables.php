<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 마감 공정 보드 — "이 날까지 공종별로 끝낸다" 는 마감 계획과, 담당자가 매일 적는 진척.
 *
 *  closeout_plans          현장 하나에 마감일 하나 (예: 11/25 까지 건축·토목·전기·배관·덕트)
 *  closeout_trades         계획 안의 공종 — 공종마다 책임자 한 명
 *  closeout_items          공종 안의 남은 일(구역·항목) — 진척률은 여기에만 있다
 *  closeout_progress_logs  진척을 바꿀 때마다 한 줄 — "최근 속도" 와 "보고 했나" 는 여기서 나온다
 *
 * 공종 진척률은 저장하지 않는다. 항목에서 매번 계산한다 — 같은 사실을 두 곳에 두면
 * 한쪽만 고쳐진다(AGENTS.md "일하는 원칙").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('closeout_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->date('deadline');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('closeout_trades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('closeout_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('trade', 30);
            // 이 공종의 진척을 적을 책임자. 계정이 없는 협력사 담당자는 이름만 적어 둔다.
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('owner_name')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['closeout_plan_id', 'trade']);
        });

        Schema::create('closeout_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('closeout_trade_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('location')->nullable();
            // 큰 일은 크게 센다 — 공종 진척률은 이 비중으로 가중 평균한다.
            $table->decimal('weight', 8, 2)->default(1);
            $table->unsignedTinyInteger('progress')->default(0);
            // 지금 막혀 있는 이유(자재 미입고·선행공정·검측 대기). 비어 있으면 막힌 게 없다.
            $table->string('blocker', 500)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('progress_updated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('closeout_progress_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('closeout_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('from_progress');
            $table->unsignedTinyInteger('to_progress');
            $table->string('note', 1000)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['closeout_item_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('closeout_progress_logs');
        Schema::dropIfExists('closeout_items');
        Schema::dropIfExists('closeout_trades');
        Schema::dropIfExists('closeout_plans');
    }
};
