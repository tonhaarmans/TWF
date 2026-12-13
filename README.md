# TransLucid Web Factory (TWF)

**Your content. Your website. Your freedom.**

TransLucid Web Factory is an independent, extensible website workshop for Windows. It turns existing knowledge and new content into customizable websites that you can build locally and publish to a hosting provider of your choice.

**[Windows 1.0.4 source and installation notes](releases/1.0.4/README.md)**

**Previous Windows release: [1.0.3 — 10 December 2026](https://github.com/tonhaarmans/TWF/releases/tag/v1.0.3).**

[Official website, installer and user guide (English / Nederlands)](https://lucid.wideopenwindows.be/)

## Why TWF?

- Work locally, without a mandatory cloud CMS or subscription.
- Import existing content instead of starting from scratch.
- Keep control of your website's content, structure, design and hosting.
- Preview and build your website on your own computer.
- Publish to your own server when you are ready.

TWF originated in the desire to turn TheBrain knowledge networks into independent websites, and has grown into a broader publishing environment.

## Features

- Import from TheBrain exports, Markdown folders, Word DOCX, CSV/spreadsheets, OPML and JSON.
- Eight built-in theme families: Default, Atlas, Beautiful Jekyll, Blowfish, Modern Business, Docsy, Paper and Shop.
- Local rich-text and HTML editing, multilingual pages, media management and theme settings.
- Static-first website generation, local previews and hosting/file-transfer tools.

Optional server-side features such as forms require suitable hosting and configuration.

## Getting started

1. Download the Windows installer from the [latest GitHub release](https://github.com/tonhaarmans/TWF/releases/latest).
2. Follow the installation and first-website instructions in the user guide.
3. Create or import a project, choose a theme, build, preview and publish.

The current application targets 64-bit Windows 10/11 and requires Microsoft Edge WebView2 Runtime. The 1.0.3 setup is unsigned. Back up existing projects before updating.

Use the official installer rather than GitHub's automatically generated source ZIP: the source tree is not a ready-to-run Windows distribution.

## Repository

| Path | Purpose |
| --- | --- |
| `payload/app/` | Website generation engine and shared assets |
| `payload/gui-web/` | Local application interface |
| `payload/desktop-source/` | Windows desktop host source |
| `payload/themes/` | Theme implementations |
| `payload/project-templates/` | Project templates and demos |
| `payload/bin/` | CLI tools and tests |
| `installer-source/` | Windows setup and installation logic |

See [BUILD.md](BUILD.md) for the known build prerequisites and the current limitations of the source-only checkout.

## Feedback and contributions

Bug reports, suggestions, documentation improvements and pull requests are welcome. Please include your TWF version, Windows version, reproduction steps and expected behaviour when reporting a problem.

Never attach hosting credentials, passwords, private project data or unredacted logs.

## Roadmap

Future development is intended to include visual design tools, extensible components and forms, broader migration/import capabilities, and Linux/macOS support. These are plans, not features of version 1.0.3.

## License and donationware

TWF's own software is licensed under the GNU General Public License v3.0. See [LICENSE](LICENSE).

Third-party components and media retain their respective licensing terms. See [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md). The GPL does not automatically apply to a user's own website content; rights in included templates, code and media must still be respected.

TWF is donationware. Donations are voluntary and do not unlock features; commercial use and redistribution of the GPL-licensed software remain subject to the GPL.

Copyright © 2026 Ton Haarmans (for original TWF material).

Thanks to the people and open-source projects that helped make TWF possible. See [acknowledgements](payload/ACKNOWLEDGEMENTS.txt).
