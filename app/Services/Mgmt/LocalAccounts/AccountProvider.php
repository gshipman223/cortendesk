<?php

// Modified by GIA Consulting: OS-specific local account scripts.

namespace App\Services\Mgmt\LocalAccounts;

/**
 * Builds the script a GIA RD agent runs for one platform.
 * Windows is the first provider; macOS and Linux can be added beside it.
 */
interface AccountProvider
{
    public function platform(): string;

    /** Read-only listing. The script prints JSON between GIA_LA_LIST markers. */
    public function listScript(): string;

    /**
     * A write script. For a password reset, $options['marker'] is a placeholder
     * the vault replaces with the secret only in the delivery envelope.
     *
     * @param  array{marker?:string,must_change?:bool,never_expires?:bool}  $options
     */
    public function actionScript(string $action, string $account, array $options = []): string;
}
