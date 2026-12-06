<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A set of jobs created together for several devices (bulk / group deploy). */
class MgmtJobBatch extends Model
{
    protected $table = 'mgmt_job_batches';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['params' => 'array'];
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(MgmtJob::class, 'batch_id');
    }

    /** @return array<string,int> state => count */
    public function stateCounts(): array
    {
        return $this->jobs()->selectRaw('state, count(*) as n')->groupBy('state')->pluck('n', 'state')
            ->map(fn ($n) => (int) $n)->all();
    }
}
