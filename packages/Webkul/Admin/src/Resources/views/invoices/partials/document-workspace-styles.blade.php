@push('styles')
    <style>
        .fw-documents .fw-document-grid {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(240px, 1fr);
            gap: 20px;
            align-items: start;
        }

        .fw-documents .fw-document-summary {
            display: grid;
            gap: 16px;
            margin-top: 16px;
        }

        .fw-documents .fw-document-summary > div + div {
            border-top: 1px solid var(--fw-line);
            padding-top: 16px;
        }

        .fw-documents .fw-document-summary dd {
            margin-top: 4px;
            font-size: 15px;
            font-weight: 650;
            overflow-wrap: anywhere;
        }

        .fw-documents .fw-document-help {
            display: block;
            margin-top: 6px;
            font-size: 12px;
            font-weight: 400;
        }

        .fw-documents .fw-document-footer {
            border-top: 1px solid var(--fw-line);
            padding-top: 16px;
        }

        .fw-documents .fw-scroll:focus-visible {
            outline: 2px solid var(--fw-accent);
            outline-offset: -2px;
        }

        .fw-documents .fw-document-table td {
            vertical-align: middle;
            overflow-wrap: anywhere;
        }

        .fw-documents .fw-document-table time {
            white-space: nowrap;
        }

        .fw-documents .fw-document-description {
            display: block;
            margin-top: 4px;
            color: var(--fw-muted);
            font-size: 12px;
            line-height: 1.55;
        }

        @media (max-width: 900px) {
            .fw-documents .fw-document-grid {
                grid-template-columns: minmax(0, 1fr);
            }

            .fw-documents .fw-document-grid > aside {
                grid-row: 1;
            }
        }

        @media (max-width: 640px) {
            .fw-documents .fw-card-heading,
            .fw-documents .fw-table td,
            .fw-documents .fw-table th {
                padding: 14px 16px;
            }

            .fw-documents .fw-header > .primary-button,
            .fw-documents .fw-document-footer > .primary-button {
                width: 100%;
                justify-content: center;
            }
        }
    </style>
@endpush
