#Requires -Version 5.1
<#
    Interactive, local-only password reset for the existing Platform Owner account.

    Security properties
      * The new password is typed at a hidden prompt (Read-Host -AsSecureString).
      * It is handed to PHP only over the child process's stdin. It is never
        placed in command-line arguments, environment variables, files, or logs.
      * The script prints no part of the password and persists nothing.
      * An explicit typed authorization phrase is required before anything runs.
      * The worker rewrites only the password column: identity, email, email
        verification, platform-owner authority, permissions and administrative
        history are preserved.
      * Existing authentication tokens for the account are revoked by the worker.

    Usage
      pwsh -File backend\scratch\reset_owner_password.ps1
#>
[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'

$email  = 'owner@tybuel.io'
$worker = Join-Path $PSScriptRoot 'reset_owner_password.php'
$phrase = "RESET $email"

if (-not (Test-Path $worker)) {
    throw "Worker script not found: $worker"
}

Write-Host "Local password reset for $email" -ForegroundColor Cyan
Write-Host "Nothing is logged; the password is sent to PHP over stdin only." -ForegroundColor DarkGray

Write-Host ''
Write-Host 'STEP 1 of 2 - authorization. This is NOT your password.' -ForegroundColor Cyan
Write-Host 'Type the phrase below exactly, then press Enter. Nothing else on the line.' -ForegroundColor DarkGray
$answer = Read-Host "Phrase: $phrase"
if ($answer.Trim() -cne $phrase) {
    Write-Host 'Aborted - authorization phrase did not match. No changes made.' -ForegroundColor Yellow
    exit 1
}

# A native child process receives stdin through $OutputEncoding; force UTF-8
# (no BOM) so non-ASCII passwords survive the pipe byte-for-byte.
$OutputEncoding = New-Object System.Text.UTF8Encoding($false)

Write-Host ''
Write-Host 'STEP 2 of 2 - new password. Typing is hidden and never displayed.' -ForegroundColor Cyan
$secret = Read-Host 'New password' -AsSecureString
$repeat = Read-Host 'Confirm new password' -AsSecureString

$bstr1 = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
$bstr2 = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($repeat)

try {
    $first  = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr1)
    $second = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr2)

    if ($first.Length -eq 0) {
        throw 'New password is empty. No changes made.'
    }
    if ($first -cne $second) {
        throw 'The two entries do not match. No changes made.'
    }

    $first | & php $worker
    if ($LASTEXITCODE -ne 0) {
        throw "Reset failed (worker exit code $LASTEXITCODE). No partial change is possible."
    }
}
finally {
    $first = $null
    $second = $null
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr1)
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr2)
}

Write-Host "Done. Sign in at /login as $email with the password you just entered." -ForegroundColor Green
