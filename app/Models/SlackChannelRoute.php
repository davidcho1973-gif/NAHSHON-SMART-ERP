<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SlackChannelRoute extends Model
{
    public const SEVERITY_RANK = ['info' => 0, 'warning' => 1, 'critical' => 2];

    protected $fillable = ['company_id', 'site_id', 'source_module', 'min_severity', 'slack_channel_id', 'channel_name'];

    public function accepts(UnifiedAlert $alert): bool
    {
        if ($this->site_id !== null && (int) $this->site_id !== (int) $alert->site_id) {
            return false;
        }
        if ($this->company_id !== null && $alert->company_id !== null && (int) $this->company_id !== (int) $alert->company_id) {
            return false;
        }
        if ($this->source_module !== null && strtoupper($this->source_module) !== strtoupper((string) $alert->source_module)) {
            return false;
        }

        return (self::SEVERITY_RANK[$alert->severity] ?? 0) >= (self::SEVERITY_RANK[$this->min_severity] ?? 1);
    }
}
