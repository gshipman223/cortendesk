<?php

// Modified by GIA Consulting: one local-account job and its sealed secret, if any.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Links a mgmt job to a local-account action. `ciphertext` is Laravel Crypt
 * (APP_KEY) of a reset password, or null. It is cleared when the job finishes.
 */
class MgmtLocalAccountOp extends Model
{
    public const LIST = 'list';

    public const RESET_PASSWORD = 'reset_password';

    public const REMOVE_PASSWORD = 'remove_password';

    public const PASSWORD_NEVER = 'password_never_expires';

    public const ENABLE = 'enable';

    public const DISABLE = 'disable';

    public const UNLOCK = 'unlock';

    public const KINDS = [
        self::LIST, self::RESET_PASSWORD, self::REMOVE_PASSWORD, self::PASSWORD_NEVER,
        self::ENABLE, self::DISABLE, self::UNLOCK,
    ];

    /** Actions that set or clear a password. Refused for non-Local accounts. */
    public const PASSWORD_KINDS = [self::RESET_PASSWORD, self::REMOVE_PASSWORD, self::PASSWORD_NEVER];

    protected $table = 'mgmt_local_account_ops';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'must_change' => 'boolean',
            'wiped_at' => 'datetime',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(MgmtJob::class, 'job_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
