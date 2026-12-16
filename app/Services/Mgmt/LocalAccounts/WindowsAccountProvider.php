<?php

// Modified by GIA Consulting: Windows local-account scripts for the GIA RD agent.

namespace App\Services\Mgmt\LocalAccounts;

use App\Models\MgmtLocalAccountOp;
use App\Services\Mgmt\InvalidParams;

/**
 * PowerShell scripts run as SYSTEM via script.run. A password is never placed
 * on a process command line: the delivery envelope carries it only as a
 * base64 slot inside the script file, the script reads that into an env var,
 * builds a SecureString, clears the env var, and deletes its temp file.
 */
final class WindowsAccountProvider implements AccountProvider
{
    public function platform(): string
    {
        return 'windows';
    }

    public function listScript(): string
    {
        return <<<'PS'
$ProgressPreference = 'SilentlyContinue'
$ErrorActionPreference = 'Stop'
# GIA_LA_LIST
$adminNames = @()
try {
  $grp = Get-LocalGroup -SID 'S-1-5-32-544' -ErrorAction Stop
  $adminNames = @(Get-LocalGroupMember -Group $grp -ErrorAction SilentlyContinue | ForEach-Object {
    $n = [string]$_.Name
    if ($n -match '\\([^\\]+)$') { $Matches[1] } else { $n }
  })
} catch {}
function ConvertTo-GiaSource([string]$principal) {
  switch ($principal) {
    'Local' { 'Local' }
    'MicrosoftAccount' { 'MicrosoftAccount' }
    'ActiveDirectory' { 'ActiveDirectory' }
    'AzureAD' { 'AzureAD' }
    default { 'Unknown' }
  }
}
$rows = @()
foreach ($u in @(Get-LocalUser)) {
  $name = [string]$u.Name
  $flags = 0
  $locked = $false
  try {
    $adsi = [ADSI]('WinNT://./' + $name + ',user')
    $flags = [int]$adsi.UserFlags.Value
    $locked = [bool]$adsi.IsAccountLocked.Value
  } catch {}
  $src = 'Unknown'
  try { $src = ConvertTo-GiaSource ([string]$u.PrincipalSource) } catch {}
  $isAdmin = $false
  foreach ($a in $adminNames) { if ($a -eq $name) { $isAdmin = $true } }
  $rows += [ordered]@{
    name = $name
    full_name = [string]$u.FullName
    enabled = [bool]$u.Enabled
    is_admin = $isAdmin
    password_required = [bool]$u.PasswordRequired
    password_last_set = $(if ($u.PasswordLastSet) { $u.PasswordLastSet.ToUniversalTime().ToString('o') } else { $null })
    password_expires = $(if ($u.PasswordExpires) { $u.PasswordExpires.ToUniversalTime().ToString('o') } else { $null })
    password_never_expires = (($flags -band 0x10000) -ne 0)
    last_logon = $(if ($u.LastLogon) { $u.LastLogon.ToUniversalTime().ToString('o') } else { $null })
    locked_out = $(if ($u.PSObject.Properties.Name -contains 'Lockout') { [bool]$u.Lockout } else { $locked })
    source = $src
  }
}
Write-Output 'GIA_LA_LIST_BEGIN'
if ($rows.Count -eq 0) { Write-Output '[]' } else { Write-Output ($rows | ConvertTo-Json -Compress -Depth 4) }
Write-Output 'GIA_LA_LIST_END'
PS;
    }

    public function actionScript(string $action, string $account, array $options = []): string
    {
        $name = self::psString($account);
        $header = <<<PS
\$ProgressPreference = 'SilentlyContinue'
\$ErrorActionPreference = 'Stop'
# GIA_LA_ACTION {$action}
\$name = {$name}

PS;

        return $header.match ($action) {
            MgmtLocalAccountOp::RESET_PASSWORD => $this->resetScript($options),
            MgmtLocalAccountOp::REMOVE_PASSWORD => <<<'PS'
Set-LocalUser -Name $name -Password (New-Object System.Security.SecureString) -PasswordNeverExpires $true
Write-Output 'GIA_LA_OK'
PS,
            MgmtLocalAccountOp::PASSWORD_NEVER => '$flag = '.(! empty($options['never_expires']) ? '$true' : '$false')."\n".<<<'PS'
Set-LocalUser -Name $name -PasswordNeverExpires $flag
Write-Output 'GIA_LA_OK'
PS,
            MgmtLocalAccountOp::ENABLE => "Enable-LocalUser -Name \$name\nWrite-Output 'GIA_LA_OK'\n",
            MgmtLocalAccountOp::DISABLE => "Disable-LocalUser -Name \$name\nWrite-Output 'GIA_LA_OK'\n",
            MgmtLocalAccountOp::UNLOCK => <<<'PS'
$adsi = [ADSI]('WinNT://./' + $name + ',user')
$adsi.IsAccountLocked = $false
$adsi.SetInfo()
Write-Output 'GIA_LA_OK'
PS,
            default => throw new InvalidParams('Unknown local account action.'),
        };
    }

    /** A single-quoted PowerShell string. The name has already been allow-listed. */
    public static function psString(string $value): string
    {
        if (! LocalAccountService::validName($value)) {
            throw new InvalidParams('account name is not allowed');
        }

        return "'".str_replace("'", "''", $value)."'";
    }

    /**
     * @param  array{marker?:string,must_change?:bool}  $options
     */
    private function resetScript(array $options): string
    {
        $marker = (string) ($options['marker'] ?? '');
        if (! preg_match('/^GIA_LA_SLOT_[0-9a-f]{32}$/', $marker)) {
            throw new InvalidParams('password slot is missing');
        }
        $must = ! empty($options['must_change']) ? '$true' : '$false';

        return <<<PS
\$mustChange = {$must}
\$slot = '{$marker}'
if (\$slot -like 'GIA_LA_SLOT_*') { throw 'secret_unavailable' }
\$tmp = Join-Path \$env:TEMP ('gia-la-' + [guid]::NewGuid().ToString('n'))
\$sec = \$null
try {
  [System.IO.File]::WriteAllText(\$tmp, \$slot)
  \$env:GIA_LA_SECRET = [System.IO.File]::ReadAllText(\$tmp)
  \$raw = [Convert]::FromBase64String(\$env:GIA_LA_SECRET)
  Remove-Item Env:\\GIA_LA_SECRET -ErrorAction SilentlyContinue
  \$text = [System.Text.Encoding]::UTF8.GetString(\$raw)
  \$sec = New-Object System.Security.SecureString
  foreach (\$ch in \$text.ToCharArray()) { \$sec.AppendChar(\$ch) }
  \$text = \$null
  \$raw = \$null
  Set-LocalUser -Name \$name -Password \$sec
  if (\$mustChange) {
    \$adsi = [ADSI]('WinNT://./' + \$name + ',user')
    \$adsi.PasswordExpired = 1
    \$adsi.SetInfo()
  }
  Write-Output 'GIA_LA_OK'
} finally {
  Remove-Item Env:\\GIA_LA_SECRET -ErrorAction SilentlyContinue
  \$sec = \$null
  if (\$tmp -and (Test-Path -LiteralPath \$tmp)) { Remove-Item -LiteralPath \$tmp -Force -ErrorAction SilentlyContinue }
  if (\$PSCommandPath) { Remove-Item -LiteralPath \$PSCommandPath -Force -ErrorAction SilentlyContinue }
}
PS;
    }
}
