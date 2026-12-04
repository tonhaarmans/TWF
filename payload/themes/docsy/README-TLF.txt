TLF Docsy 0.1.1

A native TransLucid Web Factory adaptation inspired by the open-source Docsy theme.
It does not require Hugo, Node, npm, or an internet connection at runtime.

Upstream: Docsy
License: Apache License 2.0
Upstream license is retained in vendor/LICENSE-docsy.txt.

Purpose of 0.1:
- establish Docsy as the second independent open-source TLF theme family;
- test top/sidebar/drawer navigation against TLF's canonical navigation tree;
- support Brain relations, RTL, accessibility, responsive layout and Reading Aids;
- expose the same generic capability families used by the TLF Theme Reference.

This is an adaptation, not a bundled Hugo theme. TLF emits static HTML/CSS/JS itself.

0.1.1:
- apply Panel style to generic .tlf-panel surfaces used by Theme Reference content;
- preserve relation-group panel styling;
- Flat, Bordered and Soft now share the same TLF panel contract.

0.2.0 fidelity pass
- Homepage now follows Docsy's upstream visual grammar: dark navbar, prominent cover, lead content and colored feature band.
- If project/page media exists, the cover uses it; otherwise Docsy uses its characteristic primary gradient rather than inventing project imagery.
- Inner pages retain the documentation-first navbar + sidebar composition with quieter page titles.
- TLF semantics remain unchanged; Docsy controls composition.

0.2.1 compactness pass
- Reduced homepage cover height and title scale.
- Tightened lead spacing and Explore feature grid without changing Docsy composition.

0.3.0 — Field Guide: renewed documentation portal, shared presentation settings, improved responsive layout and navigation. Existing settings retained as legacy choices.
