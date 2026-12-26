$entry = Join-Path $PSScriptRoot 'live.mjs'
Start-Process -FilePath 'node.exe' -ArgumentList ('"' + $entry + '"') -WorkingDirectory $PSScriptRoot -WindowStyle Hidden
