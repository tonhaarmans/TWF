# Build and development notes (Windows)

This document describes the inspected TWF 1.0.1 source layout and the known prerequisites. It is not yet a verified end-to-end build recipe.

## Prerequisites

- A Windows x64 development environment.
- A C# compiler and .NET Framework 4.8 targeting support.
- Microsoft WebView2 SDK and compatible WebView2 Runtime.
- A compatible Windows PHP runtime, including the extensions required by the engine.
- Windows PowerShell for installation scripts.
- Inno Setup for the graphical installer.

The exact PHP and WebView2 versions and the original compilation/packaging commands need to be recorded from the release build environment. Do not substitute arbitrary latest versions and assume that they reproduce the released installer.

## Desktop host

The C# host sources, assembly information, application manifest and icon are in `payload/desktop-source/`.

The host compiles to `TWF.exe`. It expects `runtime/php/php.exe`, `runtime/php/tlf-php.ini-template`, `gui-web/index.html` and `bin/tlf-gui-router.php` relative to the application folder. WebView2 Core, WinForms and native loader dependencies must be provided in the appropriate layout.

The host starts a local PHP server bound to loopback. Do not expose the local administration application to a public network.

## Packaging

The installer sources are `installer-source/TWF1.0.iss`, `installer-source/Setup-Bridge.ps1` and `installer-source/install-release.ps1`.

The Inno Setup definition expects a populated `TWF1.0.1.zip` in the repository root. The release manifest records file integrity and installation policies. A new package requires a matching manifest; do not reuse old hashes for changed files.

Compiled binaries and the runtime are excluded from Git. The source ZIP alone cannot be installed as a complete application. Reproducing the installer also requires the original runtime configuration, compilation and package assembly instructions, and the applicable distribution notices.

## Tests and project safety

The CLI scripts and regression tests in `payload/bin/` are used by the installation process. Test with an isolated workspace and demo content first. Never test a new build directly against a user's sole copy of a project.

Before a release, verify that installation, upgrade, import, editing, themes, build, preview and publishing work, and that existing projects, sources, settings and custom themes survive the upgrade.

## Status

Full reproducible build instructions and verified dependency versions are still to be completed. Until then, users should obtain the Windows installer from the official TWF website.
