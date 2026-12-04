<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet
    version="1.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:sitemap="http://www.sitemaps.org/schemas/sitemap/0.9"
    exclude-result-prefixes="sitemap"
>
    <xsl:output method="html" encoding="UTF-8" indent="yes"/>

    <xsl:template match="/">
        <html lang="en">
            <head>
                <meta charset="utf-8"/>
                <meta
                    name="viewport"
                    content="width=device-width, initial-scale=1"
                />
                <title>XML Sitemap | Wide Open Windows</title>

                <style>
                    :root {
                        color-scheme: dark;
                        --background: #111315;
                        --panel: rgba(255,255,255,.035);
                        --text: #eeeae3;
                        --muted: rgba(238,234,227,.58);
                        --line: rgba(255,255,255,.11);
                        --link: #eeeae3;
                    }

                    * {
                        box-sizing: border-box;
                    }

                    body {
                        margin: 0;
                        min-height: 100vh;
                        background:
                            radial-gradient(
                                circle at 75% 10%,
                                rgba(255,255,255,.055),
                                transparent 32rem
                            ),
                            var(--background);
                        color: var(--text);
                        font-family: Arial, Helvetica, sans-serif;
                        line-height: 1.55;
                    }

                    main {
                        width: min(1100px, calc(100% - 40px));
                        margin: 0 auto;
                        padding: 72px 0 96px;
                    }

                    header {
                        margin-bottom: 44px;
                    }

                    h1 {
                        margin: 0 0 12px;
                        font-family:
                            "Palatino Linotype",
                            Palatino,
                            Georgia,
                            serif;
                        font-size: clamp(2.2rem, 6vw, 4.6rem);
                        font-weight: 400;
                        letter-spacing: -.025em;
                        line-height: 1.05;
                    }

                    .intro {
                        max-width: 720px;
                        margin: 0;
                        color: var(--muted);
                    }

                    .meta {
                        display: flex;
                        flex-wrap: wrap;
                        gap: 10px 24px;
                        margin-top: 24px;
                        color: var(--muted);
                        font-size: .9rem;
                    }

                    .table-wrap {
                        overflow-x: auto;
                        border: 1px solid var(--line);
                        border-radius: 12px;
                        background: var(--panel);
                    }

                    table {
                        width: 100%;
                        border-collapse: collapse;
                    }

                    th,
                    td {
                        padding: 14px 18px;
                        border-bottom: 1px solid var(--line);
                        text-align: left;
                        vertical-align: top;
                    }

                    th {
                        color: var(--muted);
                        font-size: .75rem;
                        font-weight: 600;
                        letter-spacing: .12em;
                        text-transform: uppercase;
                    }

                    td:last-child,
                    th:last-child {
                        width: 160px;
                        white-space: nowrap;
                    }

                    tr:last-child td {
                        border-bottom: 0;
                    }

                    tbody tr:hover {
                        background: rgba(255,255,255,.035);
                    }

                    a {
                        color: var(--link);
                        text-decoration-color: rgba(238,234,227,.3);
                        text-underline-offset: .22em;
                    }

                    a:hover,
                    a:focus-visible {
                        text-decoration-color: currentColor;
                    }

                    time,
                    .muted {
                        color: var(--muted);
                    }

                    @media (max-width: 640px) {
                        main {
                            width: min(100% - 24px, 1100px);
                            padding-top: 42px;
                        }

                        th,
                        td {
                            padding: 12px;
                        }
                    }
                </style>
            </head>

            <body>
                <main>
                    <xsl:choose>
                        <xsl:when test="sitemap:sitemapindex">
                            <xsl:call-template name="sitemap-index"/>
                        </xsl:when>

                        <xsl:when test="sitemap:urlset">
                            <xsl:call-template name="url-set"/>
                        </xsl:when>
                    </xsl:choose>
                </main>
            </body>
        </html>
    </xsl:template>

    <xsl:template name="sitemap-index">
        <header>
            <h1>Wide Open Windows</h1>

            <p class="intro">
                XML sitemap index for the public pages and documents
                of the project.
            </p>

            <div class="meta">
                <span>
                    <strong>
                        <xsl:value-of select="count(sitemap:sitemapindex/sitemap:sitemap)"/>
                    </strong>
                    sitemaps
                </span>
            </div>
        </header>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Sitemap</th>
                        <th>Entries</th>
                    </tr>
                </thead>

                <tbody>
                    <xsl:for-each
                        select="sitemap:sitemapindex/sitemap:sitemap"
                    >
                        <tr>
                            <td>
                                <strong>
                                    <xsl:choose><xsl:when test="contains(sitemap:loc, 'pages-sitemap.xml')">Pages</xsl:when><xsl:when test="contains(sitemap:loc, 'documents-sitemap.xml')">Documents</xsl:when><xsl:otherwise>Sitemap</xsl:otherwise></xsl:choose>
                                </strong>
                                <br/>
                                <a href="{sitemap:loc}">
                                    <xsl:value-of select="sitemap:loc"/>
                                </a>
                            </td>

                            <td>
                                <xsl:value-of select="count(document(sitemap:loc)/sitemap:urlset/sitemap:url)"/>
                            </td>
                        </tr>
                    </xsl:for-each>
                </tbody>
            </table>
        </div>
    </xsl:template>

    <xsl:template name="url-set">
        <header>
            <h1>
                Wide Open Windows — Sitemap
            </h1>

            <p class="intro">
                Public, indexable URLs included in this sitemap.
            </p>

            <div class="meta">
                <span>
                    <strong>
                        <xsl:value-of select="count(sitemap:urlset/sitemap:url)"/>
                    </strong>
                    entries
                </span>
            </div>
        </header>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>URL</th>
                        <th>Last modified</th>
                    </tr>
                </thead>

                <tbody>
                    <xsl:for-each select="sitemap:urlset/sitemap:url">
                        <tr>
                            <td>
                                <a href="{sitemap:loc}">
                                    <xsl:value-of select="sitemap:loc"/>
                                </a>
                            </td>

                            <td>
                                <xsl:choose>
                                    <xsl:when test="sitemap:lastmod">
                                        <time>
                                            <xsl:value-of select="sitemap:lastmod"/>
                                        </time>
                                    </xsl:when>

                                    <xsl:otherwise>
                                        <span class="muted">—</span>
                                    </xsl:otherwise>
                                </xsl:choose>
                            </td>
                        </tr>
                    </xsl:for-each>
                </tbody>
            </table>
        </div>
    </xsl:template>
</xsl:stylesheet>
