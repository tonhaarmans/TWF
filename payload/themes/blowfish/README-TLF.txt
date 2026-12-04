TLF Blowfish 0.1.0

Native TransLucid Web Factory adaptation of the visual language of the open-source Blowfish Hugo theme.
No Hugo, Node, npm, Tailwind build step, or other runtime dependency is required by generated sites.

Upstream: Blowfish by Nuno Coração
License: MIT. See vendor/LICENSE-blowfish.txt.

TLF 0.1 scope: home and article layouts, top/sidebar/drawer navigation, Brain relations, responsive navigation, RTL, reading aids, width/spacing/panel capabilities, print styling, and Blowfish-inspired light/dark presentation.


0.8.0: adds Homepage style = Lite / Lowkey (dark), keeping both as theme-owned compositions.


TLF visual fallback contract (0.10.0)
------------------------------------
Blowfish declares assets/images/blowfish-preview.jpg as its presentation fallback.
TLF resolves visuals in this order: page/project Thought Image, theme fallback, no image.
The fallback is presentation-only and is never used as card/social/content metadata.
