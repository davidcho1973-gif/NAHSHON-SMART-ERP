<?php

return [
    /*
     * 회사 대화방 전체 판독(ops:read-rooms, RoomConversationReader).
     * 현장방·공지방·회사방·팀방·주제방·그룹방의 새 대화를 10분마다 묶어 읽고 업무로 보낸다.
     * 1:1 대화는 개인 대화라 기본으로 읽지 않는다 — 회사 방침으로 정하면 켠다.
     */
    /*
     * 아침 계획서 날씨·기온 — 현장 위도·경도로 Open-Meteo 예보(SiteWeather). 시험에서는 끈다
     * (외부 호출 없이 돌아야 한다). 운영에서 끄려면 OPS_WEATHER=false.
     */
    'weather' => [
        'enabled' => (bool) env('OPS_WEATHER', env('APP_ENV') !== 'testing'),
    ],

    /*
     * 다음 날 준비(ops:prepare-next-day) — «내일 할 일» 위험 작업 안전계획 초안 + 계획 없으면 확인 메시지.
     */
    'next_day' => [
        'enabled' => (bool) env('OPS_NEXT_DAY', true),
    ],

    'read_rooms' => [
        'enabled' => (bool) env('OPS_READ_ROOMS', true),
        'include_direct' => (bool) env('OPS_READ_DIRECT_ROOMS', false),
    ],
];
