# Windows 1.0.5 release build migration

The 1.0.3 workflow is a baseline-overlay build using previous binaries and a historical Actions artifact. The 1.0.4 release uses NSIS 3.11 and a separately distributed installer-source ZIP. Neither is sufficient evidence of a clean source-to-signed-installer build.

## Required work
1. Obtain and verify the exact 1.0.4 installer-source ZIP and release hashes; inspect setup.nsi, packaging scripts and dependency versions.
2. Consolidate the 1.0.4 overlay into a canonical source tree on a development branch. Preserve manifest policies and baseline hashes.
3. Pin PHP, WebView2 SDK, compiler and NSIS versions and verified download hashes. Build the desktop host from source; never use a previous TWF executable as the signing input.
4. Assemble the payload, regenerate the manifest, and build the installer using the reviewed NSIS recipe.
5. Run clean-install and upgrade tests on disposable Windows runners, including existing websites, sources, themes, settings and cancellation. Verify that locally modified managed files are protected.
6. After SignPath approval, integrate its approved artifact submission workflow. If the desktop executable is signed before packaging, regenerate payload hashes after that signature. Sign the final installer, verify its signature, and generate final SHA-256 checksums.
7. Publish only after explicit release approval. No automatic publication from pull requests.

The preflight workflow checks the existing source layout only. It is not a full build and does not sign or publish anything.
