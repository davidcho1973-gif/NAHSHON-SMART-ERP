# Conversation workspace — implementation boundary

The chat room is the entry point. The canonical ERP records remain documents, document action items, purchase requests, material receipts, daily reports and mobile expenses. Do not introduce another generic task/finance ledger to synchronize with them.

## This release

- Room header opens a mobile workspace with current documents, source conversations, analysis/action evidence, revision and separate OneDrive archive status. Cursor pagination reads current database records; failures remain failures.
- Existing purchase, receiving, personal expense, daily report, drawings and attendance screens open from chat. They retain their own permissions and canonical storage. The report screen explicitly uses the employee's assigned site; it does not silently use an unrelated room's site.
- Private rooms do not publish files into the company hub. Personal-expense screens do not post their photographs/amounts to the room. Existing ordinary room attachments remain shared with room members.
- A generic chat receipt does not prove corporate payment. Its uploader confirms payment type, amount, valid expense date and USD before it becomes one pending expense. Exact source bytes are verified; source_ref is serialized under a document lock. Reanalysis cannot overwrite reviewed values. Other-entry duplicate suspects are flagged through the existing duplicate service. This is submission, not approval or payment.
- Explicit receipt-intake messages (the separate receipt capture flow) preserve their existing pending-draft workflow and manager review. Never create a second expense for that document.
- Company-document permissions still apply. An active employee can read and submit only their own original chat receipt through this narrow endpoint; this does not open the general document hub or another user's mailbox.

## Further integration, not claimed as complete

The workspace does not yet turn every arbitrary text message into a mutating ERP command. Equipment/rental/vehicle management, contract BOQ allocations, submittal revisions, multi-project cost splitting and end-to-end claim readiness remain their existing modules until purpose-specific conversations and audited transitions are connected. Email/Kakao collection and shared-mail consent are not changed by this release. No external-folder watcher, new always-on agent, auto approval, purchasing or payment is enabled.

Future adapters must preserve source message/file IDs and revision, actor/scope, explicit sharing, minimum missing-field questions, canonical destination ID, idempotency, actual completion evidence and rollback history. Collection, analysis, draft submission, approval, ordering, receiving, inspection and claim eligibility are separate states.
