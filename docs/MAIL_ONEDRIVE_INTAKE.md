# Outlook → OneDrive → ERP pilot

The existing `/email-ai` inbox owns the workflow. No second mailbox database or permanent worker is added.

1. The owner can run a bounded `703K` subject search (three messages), including repair of missing attachments on previously ingested messages. The normal delta cursor is untouched. Unsupported file extensions and inline signature images retain the existing intake policy; this pilot does not claim all mailbox history is imported.
2. Open each source/attachment, analyze one private document on demand, and edit its summary, category, project and WBS item. WBS choices must belong to the selected project. Originals are never rewritten by editing summary/classification.
3. OneDrive authorization is optional and incremental (`Files.ReadWrite` in addition to existing `Mail.Read`). OAuth must return the same Microsoft identity already connected to the ERP user. No mail write/send permission is requested, and connecting storage does not trigger broad mailbox ingestion.
4. Original bytes are stored in `나손 ERP 개인보관 / project / category / mail-thread / UUID-filename`. The service checks the root, every folder and any existing target for sharing permissions, fails closed on unknown identities/links, and does not create sharing permissions. **The staff dropbox is not used for private originals.** Company readers open approved originals through ERP authorization rather than a new public sharing link. This is deliberately separate from the shared employee upload folder.
5. Archive success requires downloading the saved object and checking SHA-256 against the ERP original. Repeated uploads reuse a verified matching object; mismatches are not overwritten. Classification changes may create a new classified archival copy; old copies remain preserved. File limit: 100MB for this pilot.
6. The owner explicitly checks documents to share with a project. Unselected new replies/attachments stay private. Company AI excludes private mail even for the owner; private classification does not harvest company knowledge or create downstream company tasks/expenses. Unshare removes the existing integrated mirror and stops company retrieval, while preserving private source/classification. Already downloaded copies cannot be recalled.

## Operation

- Mail and attachments use OpenAI only, with native PDF file parts, images and locally extracted email/workbook text. The owner requested the current flagship GPT-6.2 Astra and automatic upgrades. `mail-ai:refresh-model` checks available stable `gpt-X[.Y]-astra` aliases daily at 05:20 America/New_York; first analysis also refreshes a stale policy. A synthetic quantity/date structured-output probe gates promotion. Failure retains the last verified model; no initial success means analysis stops rather than silently using an old model. New naming families need a policy update; this is not a guarantee that all future model names can be ranked. Existing non-mail engine choices are unchanged. No private input is used for candidate probing. The active model/check status appears in the inbox.
- API reference: https://developers.openai.com/api/docs/models/gpt-6.2-astra and https://developers.openai.com/api/docs/guides/file-inputs . Actual account model access must still be tested.

- Uses the existing confidential Microsoft application and `MICROSOFT_MAIL_*` settings. Add delegated `Files.ReadWrite` to that application's consent setup if required by the tenant, then use the inbox's OneDrive connect action. Never copy browser tokens into configuration.
- The persistent document worker was intentionally stopped by the owner; this change does not restart it. Per-document analysis runs only on an explicit request. Normal background sync/queued analysis is not represented as continuously healthy.
- No live mail or credentials belong in source control or automated tests. Microsoft/OneDrive regression tests use HTTP fakes and a disposable PostgreSQL database.
- Actual live verification must record message/document IDs, attachment count, returned drive item ID, SHA-256 match, and private/shared state. A successful fake test or OAuth callback is not an upload receipt.

Microsoft API references: https://learn.microsoft.com/en-us/graph/api/driveitem-put-content and https://learn.microsoft.com/en-us/graph/api/message-list-attachments
