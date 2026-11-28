# Build script for Mombasa Mall Basement Parking Desktop Program
# Compiles a standalone native Windows GUI executable with embedded Mombasa Mall logo & icon.

$ErrorActionPreference = 'Stop'

$desktopDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$projectDir = Split-Path -Parent $desktopDir
$logoIconPng = Join-Path $projectDir 'assets\img\logo-icon.png'
$logoWordmarkPng = Join-Path $projectDir 'assets\img\logo-wordmark.png'
$icoPath = Join-Path $desktopDir 'MombasaMallParking.ico'
$sourcePath = Join-Path $desktopDir 'Program.cs'
$exePath = Join-Path $desktopDir 'MombasaMallParking.exe'

if (-not (Test-Path $logoIconPng)) { throw "Missing logo icon: $logoIconPng" }
if (-not (Test-Path $logoWordmarkPng)) { throw "Missing logo wordmark: $logoWordmarkPng" }

Write-Host '[1/3] Generating multi-resolution Windows icon (.ico) from Mombasa Mall logo...'

Add-Type -AssemblyName System.Drawing

function New-RoundedBadgeBitmap {
    param(
        [System.Drawing.Image]$SourceImage,
        [int]$Size
    )
    $bmp = New-Object System.Drawing.Bitmap($Size, $Size, [System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
    $g = [System.Drawing.Graphics]::FromImage($bmp)
    $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
    $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
    $g.CompositingQuality = [System.Drawing.Drawing2D.CompositingQuality]::HighQuality
    $g.PixelOffsetMode = [System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
    $g.Clear([System.Drawing.Color]::Transparent)

    $margin = [Math]::Max(1, [int][Math]::Round($Size * 0.04))
    $rectSize = $Size - ($margin * 2)
    $radius = [Math]::Max(3, [int][Math]::Round($rectSize * 0.22))
    $diameter = $radius * 2

    $path = New-Object System.Drawing.Drawing2D.GraphicsPath
    $path.AddArc($margin, $margin, $diameter, $diameter, 180, 90)
    $path.AddArc($margin + $rectSize - $diameter, $margin, $diameter, $diameter, 270, 90)
    $path.AddArc($margin + $rectSize - $diameter, $margin + $rectSize - $diameter, $diameter, $diameter, 0, 90)
    $path.AddArc($margin, $margin + $rectSize - $diameter, $diameter, $diameter, 90, 90)
    $path.CloseFigure()

    $bgBrush = New-Object System.Drawing.SolidBrush([System.Drawing.Color]::White)
    $g.FillPath($bgBrush, $path)

    $borderWidth = [Math]::Max(1.0, $Size * 0.045)
    $borderPen = New-Object System.Drawing.Pen([System.Drawing.Color]::FromArgb(17, 111, 199), $borderWidth)
    $g.DrawPath($borderPen, $path)

    # Center logo mark inside badge
    $pad = [Math]::Round($Size * 0.17)
    $availW = $Size - ($pad * 2)
    $availH = $Size - ($pad * 2)
    $scale = [Math]::Min($availW / $SourceImage.Width, $availH / $SourceImage.Height)
    $drawW = $SourceImage.Width * $scale
    $drawH = $SourceImage.Height * $scale
    $drawX = ($Size - $drawW) / 2.0
    $drawY = ($Size - $drawH) / 2.0

    $g.DrawImage($SourceImage, [float]$drawX, [float]$drawY, [float]$drawW, [float]$drawH)

    $bgBrush.Dispose()
    $borderPen.Dispose()
    $path.Dispose()
    $g.Dispose()
    return $bmp
}

$srcImg = [System.Drawing.Image]::FromFile($logoIconPng)
$sizes = @(16, 32, 48, 64, 128, 256)
$pngBuffers = @()

try {
    foreach ($sz in $sizes) {
        $bmp = New-RoundedBadgeBitmap -SourceImage $srcImg -Size $sz
        $ms = New-Object System.IO.MemoryStream
        $bmp.Save($ms, [System.Drawing.Imaging.ImageFormat]::Png)
        $pngBuffers += ,([PSCustomObject]@{ Size = $sz; Bytes = $ms.ToArray() })
        $ms.Dispose()
        $bmp.Dispose()
    }
} finally {
    $srcImg.Dispose()
}

$fs = [System.IO.File]::Create($icoPath)
$bw = New-Object System.IO.BinaryWriter($fs)
try {
    # ICONDIR header
    $bw.Write([UInt16]0)                    # Reserved
    $bw.Write([UInt16]1)                    # Type = ICO
    $bw.Write([UInt16]$pngBuffers.Count)    # Count

    $offset = 6 + (16 * $pngBuffers.Count)
    foreach ($entry in $pngBuffers) {
        $dimByte = if ($entry.Size -ge 256) { [byte]0 } else { [byte]$entry.Size }
        $bw.Write($dimByte)                 # Width
        $bw.Write($dimByte)                 # Height
        $bw.Write([byte]0)                  # Color count
        $bw.Write([byte]0)                  # Reserved
        $bw.Write([UInt16]1)                # Planes
        $bw.Write([UInt16]32)               # Bit count
        $bw.Write([UInt32]$entry.Bytes.Length)
        $bw.Write([UInt32]$offset)
        $offset += $entry.Bytes.Length
    }

    foreach ($entry in $pngBuffers) {
        $bw.Write($entry.Bytes)
    }
} finally {
    $bw.Dispose()
    $fs.Dispose()
}

Write-Host '[2/3] Compiling MombasaMallParking.exe (native Windows GUI, zero console window)...'

$csc = 'C:\Windows\Microsoft.NET\Framework64\v4.0.30319\csc.exe'
if (-not (Test-Path $csc)) {
    $csc = 'C:\Windows\Microsoft.NET\Framework\v4.0.30319\csc.exe'
}
if (-not (Test-Path $csc)) {
    throw 'Could not locate .NET Framework csc.exe compiler.'
}

$cscArgs = @(
    '/nologo',
    '/target:winexe',
    '/optimize+',
    '/platform:anycpu',
    "/win32icon:$icoPath",
    "/resource:$logoWordmarkPng,MombasaMallParking.logo-wordmark.png",
    "/resource:$logoIconPng,MombasaMallParking.logo-icon.png",
    "/resource:$icoPath,MombasaMallParking.app.ico",
    '/reference:System.dll',
    '/reference:System.Drawing.dll',
    '/reference:System.Windows.Forms.dll',
    "/out:$exePath",
    $sourcePath
)

& $csc @cscArgs
if ($LASTEXITCODE -ne 0) {
    throw "Compilation failed with exit code $LASTEXITCODE"
}

Write-Host "[3/3] Built successfully: $exePath"
Get-Item $exePath | Select-Object Name, Length, LastWriteTime
