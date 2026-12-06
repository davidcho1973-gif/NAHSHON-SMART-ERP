<?php

return [
    /*
     * 회사 대화방 전체 판독(ops:read-rooms, RoomConversationReader).
     * 현장방·공지방·회사방·팀방·주제방·그룹방의 새 대화를 10분마다 묶어 읽고 업무로 보낸다.
     * 1:1 대화는 개인 대화라 기본으로 읽지 않는다 — 회사 방침으로 정하면 켠다.
     */
    'read_rooms' => [
        'enabled' => (bool) env('OPS_READ_ROOMS', true),
        'include_direct' => (bool) env('OPS_READ_DIRECT_ROOMS', false),
    ],
];
