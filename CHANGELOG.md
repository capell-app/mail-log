# Changelog

## 1.x-dev

- When a package is removed, its messages that were never sent leave the message catalogue. Messages that were sent stay.
- Initial Mail Log package.
- A message catalogue lists every email and notification the site can send, on any channel, including ones never sent. A new kind of message is marked New and administrators are notified once; it is still sent. Each logged email records its owning package and the job, command or route that sent it.
- Delivery, bounce and complaint reports now arrive from Mailgun, SES (through SNS) and Resend as well as Postmark, each verified with its own documented signature. A report can only move an email forward, never back.
- Opens and clicks are off by default. An administrator switches them on per message source in the catalogue, and never for sign-in or security mail. Only a first-seen time and a count are kept, with no IP address or user agent.
- A Spam complaints page counts complaints by source and by day. The recipient appears only as a shortened hash.
- A complaint or hard bounce suppresses that recipient. Sending checks the list through the `RecipientSuppressionList` contract, which other packages can tag their own list into. Complaints never block security mail.
- Held messages now follow the retention setting and privacy erasure. The daily clean-up discards held messages older than the retention period, and erasing a person discards every held message addressed to them, deleting its stored body and addresses. Held messages store keyed recipient hashes for this; run the new migration. A held message stuck in sending because a release died mid-send is covered too: it is discarded, never sent again.
- The SES webhook replay window is capped at one hour, as for Mailgun and Resend.
- The package health check warns while recipient hashing falls back to the application key, because rotating that key orphans every stored hash. Set `CAPELL_MAIL_LOG_HASH_SECRET` separately from `APP_KEY`.
- The message catalogue is refreshed when a package is installed or turned on, and once a day. Before, every request and command read the code of all packages again, which took about 40 MB with every package on.
