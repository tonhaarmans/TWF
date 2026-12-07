# Third-party notices

The TWF software is licensed under GNU GPL v3.0. This notice identifies separate upstream components and media. It does not grant new rights in third-party material or replace the original license notices. Preserve the upstream copyright and license texts when redistributing applicable components.

## Bundled PHP libraries

The following licenses are identified by the actual package manifests and license files in the source tree.

| Component | Declared license | Original license text |
| --- | --- | --- |
| phpseclib/phpseclib | MIT | [LICENSE](payload/gui-web/transfer-vendor/phpseclib/LICENSE) |
| paragonie/random_compat | MIT | [LICENSE](payload/gui-web/transfer-vendor/random_compat/LICENSE) |
| paragonie/constant_time_encoding | MIT | [LICENSE.txt](payload/gui-web/transfer-vendor/constant_time_encoding/LICENSE.txt) |

## Adapted themes

TWF includes native theme adaptations, not a requirement to install upstream site generators.

| Upstream project | License | Original license text |
| --- | --- | --- |
| Beautiful Jekyll — Dean Attali | MIT | [LICENSE](payload/themes/beautiful-jekyll/vendor/LICENSE-beautiful-jekyll.txt) |
| Blowfish — Nuno Coração | MIT | [LICENSE](payload/themes/blowfish/vendor/LICENSE-blowfish.txt) |
| Modern Business — Start Bootstrap LLC | MIT | [LICENSE](payload/themes/modern-business/vendor/LICENSE-startbootstrap-modern-business.txt) |
| Docsy | Apache-2.0 | [LICENSE](payload/themes/docsy/vendor/LICENSE-docsy.txt) |

Existing theme readme files describe the TWF adaptations. Any applicable upstream notices must also be retained, including Apache NOTICE material if present in the applicable upstream distribution.

## Images and demonstration content

The GPL notice for TWF software does not relicense third-party photography, logos or other independently licensed media.

The source tree includes these existing photo attributions:

- Beautiful Jekyll fallback hero: Pexels contributor therato, via the upstream Docsy example assets. See [photo credit](payload/themes/beautiful-jekyll/assets/images/PHOTO-CREDIT.txt).
- Paper fallback photography: Peter de Vink / Pexels, via upstream Docsy example content. See [image guidelines](payload/themes/paper/IMAGE-GUIDELINES.txt).

Pexels content is subject to the [Pexels License](https://www.pexels.com/license/) and [terms](https://www.pexels.com/terms-of-service/), not the GPL. Do not redistribute it on a standalone basis where prohibited. The presence of a credit is not a separate grant of redistribution permission.

Image provenance and redistribution permissions for remaining demo photographs, preview images and historical copies must be established before redistributing the full source repository or distribution package. The listed credits are not a complete media rights inventory.

## External runtime and Windows installer

The Windows distribution uses PHP and its runtime dependencies, Microsoft WebView2 and the .NET Framework. Inno Setup is used to build the Windows installer. These components are separately licensed; their licenses and redistribution terms must be preserved. The source checkout excludes compiled executables, DLLs and the bundled PHP runtime. Exact dependency versions, applicable notices and any required corresponding source must be recorded for the distributed installer.

This inventory describes the inspected source checkout; it is not a complete license audit of the independently distributed Windows binaries.
