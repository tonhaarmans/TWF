# Code signing policy / Beleid voor digitale ondertekening

Status: proposed, pending SignPath approval and implementation.

## English

TransLucid Web Factory is maintained by Ton Haarmans. Official Windows releases are intended to be signed through SignPath Foundation if accepted. No current release is represented as SignPath-signed.

- Maintainer and release approver: Ton Haarmans. The same individual currently performs both roles; any additional separation required by SignPath must be arranged before signing.
- Source: https://github.com/tonhaarmans/TWF
- Only reviewed, traceable release commits and artifacts produced by an approved GitHub Actions workflow may be submitted for signing. No arbitrary uploaded executables.
- Require multifactor authentication for accounts with release or signing access. Restrict workflow permissions and protect release branches and tags before activation.
- Verify dependencies, build logs, tests, and artifact provenance before approval. Do not expose signing credentials to untrusted pull requests.
- Verify signatures after signing and generate SHA-256 checksums from the final distributed files. Preserve upgrade and project protection tests.
- Report suspected compromise privately to the maintainer using the official website contact channel. Suspend affected releases and notify the signing provider promptly.

## Nederlands

TransLucid Web Factory wordt onderhouden door Ton Haarmans. Na eventuele toelating worden officiële Windows-releases via SignPath Foundation ondertekend. Huidige releases worden niet als SignPath-ondertekend voorgesteld.

- Onderhouder en releasegoedkeurder: Ton Haarmans. Beide rollen liggen momenteel bij dezelfde persoon; eventuele vereiste functiescheiding moet vóór activering worden geregeld.
- Broncode: https://github.com/tonhaarmans/TWF
- Alleen gecontroleerde, herleidbare releasecommits en uitvoerbestanden uit een goedgekeurde GitHub Actions-workflow komen voor ondertekening in aanmerking.
- Vereis multifactorauthenticatie, minimale rechten en bescherming van releasebranches en tags vóór activering.
- Controleer afhankelijkheden, buildlogs, tests en herkomst. Stel ondertekeningsgegevens niet bloot aan onbetrouwbare pull requests.
- Verifieer handtekeningen en bereken SHA-256-controlesommen na ondertekening. Behoud upgrade- en projectbeschermingstests.
- Meld vermoedelijke compromittering vertrouwelijk via het officiële contactkanaal; schort getroffen releases op en informeer de ondertekeningsdienst.
