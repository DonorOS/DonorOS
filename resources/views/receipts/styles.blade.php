@page {
    margin: 0.85in 0.85in 0.8in;
}

body {
    margin: 0;
    color: #111111;
    font-family: 'DejaVu Sans', sans-serif;
    font-size: 9.5pt;
    line-height: 1.45;
}

table {
    width: 100%;
    border-collapse: collapse;
}

.page {
    page-break-after: always;
}

.page-last {
    page-break-after: auto;
}

.masthead td {
    padding: 0;
    vertical-align: top;
}

.organization {
    font-size: 17pt;
    font-weight: bold;
    line-height: 1.2;
}

.right {
    text-align: right;
}

.eyebrow {
    color: #5b6660;
    font-size: 7pt;
    letter-spacing: 0.9pt;
    text-transform: uppercase;
}

.number {
    margin-top: 2pt;
    font-family: 'DejaVu Sans Mono', monospace;
    font-size: 11pt;
}

.muted {
    color: #5b6660;
}

.strong {
    font-weight: bold;
}

.rule {
    margin: 12pt 0 16pt;
    border-top: 1.2pt solid #111111;
}

.parties td {
    width: 50%;
    padding: 0 16pt 0 0;
    vertical-align: top;
}

.lead {
    margin: 22pt 0 12pt;
}

.facts th {
    width: 44%;
    padding: 6pt 0;
    border-bottom: 0.5pt solid #d9ddd8;
    color: #5b6660;
    font-weight: normal;
    text-align: left;
}

.facts td {
    padding: 6pt 0;
    border-bottom: 0.5pt solid #d9ddd8;
    text-align: right;
}

.facts tr.total th,
.facts tr.total td {
    border-bottom: 1.2pt solid #111111;
    color: #111111;
    font-weight: bold;
}

.ledger th {
    padding: 5pt 8pt 5pt 0;
    border-bottom: 1.2pt solid #111111;
    color: #5b6660;
    font-size: 7pt;
    font-weight: normal;
    letter-spacing: 0.6pt;
    text-align: left;
    text-transform: uppercase;
}

.ledger td {
    padding: 5pt 8pt 5pt 0;
    border-bottom: 0.5pt solid #d9ddd8;
    font-size: 8.5pt;
    vertical-align: top;
}

.ledger .num {
    padding-right: 0;
    text-align: right;
    white-space: nowrap;
}

.ledger tr.total td {
    border-top: 1.2pt solid #111111;
    border-bottom: none;
    font-weight: bold;
}

.disclosure {
    margin-top: 20pt;
    padding: 10pt 12pt 11pt;
    background: #f6f7f5;
}

.disclosure p {
    margin: 4pt 0 0;
    font-size: 8.5pt;
}

.closing {
    margin-top: 18pt;
}

.signer {
    margin-top: 20pt;
}

.footnote {
    margin-top: 26pt;
    padding-top: 6pt;
    border-top: 0.5pt solid #d9ddd8;
    color: #5b6660;
    font-size: 7.5pt;
}

@media screen {
    body {
        max-width: 7in;
        margin: 0 auto;
        padding: 0.5in 0.4in;
    }
}
