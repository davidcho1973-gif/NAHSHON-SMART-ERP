(function (root) {
  'use strict';
  const money = value => typeof value === 'number' && Number.isFinite(value)
    ? '$' + value.toLocaleString('en-US', {minimumFractionDigits:2,maximumFractionDigits:2}) : '확인 필요';
  function ledgerText(cost) {
    if (!cost) return '';
    return ' · 재무 원장 실적 ' + money(cost.actual) + ' / 계획 ' + money(cost.planned)
      + (cost.pending !== 0 ? ' (승인 대기 ' + money(cost.pending) + ')' : '');
  }
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  function laborHtml(data) {
    if (!data) return '';
    const count=value=>Number.isInteger(value) && value>=0 ? String(value) : '확인 필요';
    return '<section class="card" style="padding:16px;margin-bottom:16px" aria-label="공정별 노무원가 대조"><strong>배분된 노무원가 · '+money(data.amount)+'</strong>'
      + '<p style="margin:8px 0">급여 원장 지급처리 '+money(data.payroll_marked_paid_amount)+' · 승인 후 미지급 '+money(data.payroll_approved_unpaid_amount)+'</p>'
      + '<p style="margin:8px 0">검증된 배분 '+count(data.verified_allocation_count)+'건 · 기존 경비 연결 '+count(data.ledger_linked_allocation_count)+'건 · 경비 연결 확인 '+count(data.ledger_unlinked_allocation_count)+'건</p>'
      + (data.complete===true?'':'<p style="color:#9a580b">확인 필요 · 이 프로젝트 정정 배분 '+count(data.stale_allocation_count)+'건 · 현장 미배분 '+count(data.site_unallocated_timesheet_count)+'건 · 현장 근거 정정 '+count(data.site_stale_timesheet_count)+'건</p>')
      + '<small>'+esc(data.note || '같은 급여의 공정별 귀속입니다. 재무 원장 실적에 다시 더하지 마세요.')+' '+esc(data.unallocated_note || '')+'</small></section>';
  }
  const api={ledgerText,money,laborHtml};
  if (typeof module !== 'undefined' && module.exports) module.exports=api;
  root.WbsCostSummary=api;
})(typeof window === 'undefined' ? globalThis : window);
