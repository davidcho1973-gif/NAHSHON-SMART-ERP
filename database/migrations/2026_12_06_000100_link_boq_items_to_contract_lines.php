<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 물량/BOQ 줄 → 원청 계약 줄. 여러 BOQ 줄이 계약 줄 하나에 매달린다.
 *
 * 원인(2026-12-06): BOQ 대장과 계약 기성 행이 같은 품목·수량을 따로 들고 있었고 서로를
 * 가리키는 칸이 없었다. 입고·설치·청구는 계약 줄에 쌓이는데 우리 견적은 BOQ 에만 있어서,
 * 계약 줄마다 «받을 돈 대 들어간 돈» 을 잴 수 없었다. 703K 대조 결과 두 장부는 1:1 이 아니다
 * (계약 350줄 중 이름이 확실히 겹치는 것 44줄, 단위도 LF2/YD3 대 LF/CY) — 그래서 합치지 않고
 * 다대일로 잇는다.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boq_items', function (Blueprint $table): void {
            $table->foreignId('contract_boq_line_id')->nullable()->after('wbs_activity_id')
                ->constrained('contract_boq_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('boq_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('contract_boq_line_id');
        });
    }
};
