<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * G05: one backup of the panel. It is a restic snapshot with the dump of the panel database,
 * the settings and the certificates of the panel, and the identity of the agent of the panel
 * server (agent/internal/actions/panelbackup.go). "cf-agent panel restore" puts it back.
 */
#[Fillable(['kind', 'restic_id', 'size_bytes', 'target'])]
class PanelSnapshot extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}
