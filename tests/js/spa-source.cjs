// ERP SPA 를 이루는 소스 — PHP 시험의 Tests\TestCase::SPA_SOURCE_FILES 와 같은 목록이다.
// 2026-12-03 에 본체 스크립트가 뷰에서 public/js/erp-app.js 로 옮겨졌다. 시험마다 경로를
// 따로 적으면 다음에 또 옮길 때 일부만 고쳐진다 — 여기 한 곳만 본다.
const fs = require('node:fs');
const path = require('node:path');

const SPA_SOURCE_FILES = [
  'resources/views/smart-company/index.blade.php',
  'public/js/erp-app.js',
];

module.exports = SPA_SOURCE_FILES
  .map((file) => fs.readFileSync(path.resolve(__dirname, '../..', file), 'utf8'))
  .join('\n');
