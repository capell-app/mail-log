# Mail Log Docs

Mail Log keeps a record of every email and mail notification the site sends, with delivery, bounce and spam-complaint outcomes from Postmark, Mailgun, SES or Resend.

Start at the [package README](../README.md) when deciding whether to install this package. Use the docs below for setup, extension, debugging and verification details.

## Guides

| Doc                                           | Use it for                                                                         |
| --------------------------------------------- | ---------------------------------------------------------------------------------- |
| [Admin Guide](admin-guide.md)                 | Trace an email, connect delivery reports and set how long rows are kept.           |
| [Overview](overview.md)                       | Package boundary, runtime surfaces, install notes, and first troubleshooting path. |
| [Reference](reference.md)                     | Configuration, environment keys, commands, routes and permissions.                 |
| [Extension Contracts](extension-contracts.md) | The contributions and contracts the package registers with Capell.                 |

## Next

| Related doc                                             | Why                                                             |
| ------------------------------------------------------- | --------------------------------------------------------------- |
| [Repository package docs](../../../docs/README.md)      | Cross-package workflow index and install-order notes.           |
| [Login Audit](../../login-audit/docs/overview.md)       | Neighbouring operations log for sign-in activity.               |
| [Privacy Centre](../../privacy-center/docs/overview.md) | Runs the export and erase requests this package contributes to. |
