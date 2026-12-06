<?php

namespace App\Services\Slack;

use RuntimeException;

final class SlackArchiveBusy extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('같은 Slack 원본의 보관 작업이 진행 중입니다. 잠금 만료 후 다시 시도합니다.');
    }
}
