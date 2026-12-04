{{--
  아이콘(Phosphor) — 화면마다 따로 넣지 않고 여기 한 곳에서만 넣는다.

  원인 (2026-12-03): 8개 화면이 아이콘 스크립트를
  각자 넣고 있었다(unpkg 의 버전 없는 주소). 버전이 고정되지 않아 배포 없이도 아이콘이 바뀔 수 있었고, 렌더를 막는
  스크립트가 굵기 6종(thin·light·bold·fill·duotone·regular) 스타일을 전부 받았다.
  실제로 쓰는 것은 기본(regular) 하나뿐이다. 굵기를 더 쓰게 되면 여기에 한 줄 더한다.
  PhosphorIconsTest 가 이 약속을 지킨다.
--}}
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.2/src/regular/style.css">
