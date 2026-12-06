<?php

// Modified by GIA Consulting: GIA RD remote management.

namespace App\Services\Mgmt;

use InvalidArgumentException;

/** A job's params failed spec §6 validation, or the job may not be created. */
class InvalidParams extends InvalidArgumentException {}
