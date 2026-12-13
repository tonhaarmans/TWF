# TransLucid Web Factory 1.0.4 for Windows

13 December 2026 · Stable · Revision 39

The Build panel reports progress and elapsed time. You can cancel a running build. After cancellation, build again and preview the result before publishing. The Windows wizard checks the package and PHP runtime before installation.

Close the application after builds and uploads finish. Back up your websites and run TWF1.0.4-Setup.exe over the existing installation. Keep your existing project folders. The installer is unsigned.

## Source layout

This directory contains the 1.0.4 changes as an overlay so the older Windows test workflows retain their original fixtures. Use the files under payload in preference to the corresponding files at the repository root. The release manifest identifies the exact shipped files. Compiled dependencies are distributed separately.

To build the installer, extract the matching TWF1.0.4-Installer-Source.zip, which includes the prepared runtime and application package. Check its SHA-256 against TWF1.0.4-SHA256.txt. Run `makensis setup.nsi` with NSIS 3.11 in the extracted folder. The older Inno Setup scripts at the repository root are for earlier releases.
