# run-combined-v1.ps1 - Combined regression runner, main 0a40a05, no patch
# Syncs verification copy to origin/main, builds, runs test-combined-v1.ps1
$ErrorActionPreference = 'Continue'
Write-Host 'RUNNER Combined v1 (all work regression)'
$RepoPath = 'C:\Users\Abbas\Documents\POS-Stage1-Verification'
$BaseCommit = '0a40a05'
$TestScriptName = 'test-combined-v1.ps1'
function Fail($Message) { Write-Host "SETUP FAILURE: $Message" -ForegroundColor Red; exit 1 }
function Invoke-Checked($Label, $FilePath, $Arguments) {
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    & $FilePath @Arguments 2>&1 | ForEach-Object { Write-Host $_ }
    $code = $LASTEXITCODE
    $ErrorActionPreference = $previous
    if ($code -ne 0) { Fail "$Label failed with exit code $code" }
}
if (-not (Test-Path -LiteralPath (Join-Path $RepoPath '.git'))) {
    Fail "Verification copy not found at $RepoPath"
}
$testPath = $null
foreach ($dir in @("$env:USERPROFILE\Downloads", "$env:USERPROFILE\Desktop", $RepoPath)) {
    $candidate = Join-Path $dir $TestScriptName
    if (Test-Path -LiteralPath $candidate) { $testPath = $candidate; break }
}
if (-not $testPath) { Fail "$TestScriptName nahi mili - pehle download karein" }
Write-Host "Test script found: $testPath"
Set-Location -LiteralPath $RepoPath
Invoke-Checked 'git fetch' 'git' @('fetch', 'origin', 'main')
$dirty = @(git status --porcelain)
if ($dirty.Count -gt 0) {
    Write-Host 'Local changes mile, stash kar raha hoon (data mehfooz rahega):'
    $dirty | ForEach-Object { Write-Host "  $_" }
    Invoke-Checked 'git stash' 'git' @('stash', 'push', '-u', '-m', 'runner resync before Combined v1')
}
Invoke-Checked 'git checkout main' 'git' @('checkout', 'main')
Invoke-Checked 'git fast-forward' 'git' @('merge', '--ff-only', 'origin/main')
$head = (git rev-parse --short HEAD).Trim()
Write-Host "Head: $head (expected base $BaseCommit ya us se aagay)"
if (-not (Test-Path -LiteralPath (Join-Path $RepoPath 'node_modules'))) {
    Invoke-Checked 'npm install' 'npm' @('install')
}
Invoke-Checked 'build' 'npm' @('run', 'build')
Invoke-Checked 'test script' 'powershell' @('-ExecutionPolicy', 'Bypass', '-File', $testPath)
Write-Host 'RUNNER PASS Combined v1 (all work regression)' -ForegroundColor Green
