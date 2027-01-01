# Changelog

## Unreleased

- When an administrator allows mail to an address again, who did it is kept beside the time. Run the new migration.
- The screens and the guide use plain words: held messages show the name of the message that sent them, the message catalogue opens with fewer columns, and the texts name every mail service that can report deliveries.
- Sign-in mail of any package goes out while all messages are paused, not only the mail Mail Log knows by name. It keeps its own, higher limit.
- Notices to administrators are in the language of each administrator. Before, they were in that of the visitor whose mail caused them.
- Lists, clean-ups and links between tables find their rows through an index. Run the new migration.

## 1.x-dev

- When a package is removed, its messages that were never sent leave the message catalogue. Messages that were sent stay.
- A released notification is written in the language it was held in, not the language of the administrator who releases it. The code of its recipient is removed once it is sent, and a release that could not send everything shows a warning instead of a success.
- Initial Mail Log package.
- A message catalogue lists every email and notification the site can send, on any channel, including ones never sent. A new kind of message is marked New and administrators are notified once; it is still sent. Each logged email records its owning package and the job, command or route that sent it.
- Delivery, bounce and complaint reports now arrive from Mailgun, SES (through SNS) and Resend as well as Postmark, each verified with its own documented signature. A report can only move an email forward, never back.
- Opens and clicks are off by default. An administrator switches them on per message source in the catalogue, and never for sign-in or security mail. Only a first-seen time and a count are kept, with no IP address or user agent.
- A Spam complaints page counts complaints by source and by day. The recipient appears only as a shortened hash.
- A complaint or hard bounce suppresses that recipient. Sending checks the list through the `RecipientSuppressionList` contract, which other packages can tag their own list into. Complaints never block security mail.
- Held messages now follow the retention setting and privacy erasure. The daily clean-up discards held messages older than the retention period, and erasing a person discards every held message addressed to them, deleting its stored body and addresses. Held messages store keyed recipient hashes for this; run the new migration. A held message stuck in sending because a release died mid-send is covered too: it is discarded, never sent again.
- An administrator can allow mail to an address again after a bounce or spam complaint, from an email that went to it. Before, nothing could take an address off the list, and password resets to it were stopped for good.
- The SES webhook replay window is capped at one hour, as for Mailgun and Resend.
- The package health check warns while recipient hashing falls back to the application key, because rotating that key orphans every stored hash. Set `CAPELL_MAIL_LOG_HASH_SECRET` separately from `APP_KEY`.
- The message catalogue is refreshed when a package is installed or turned on, and once a day. Before, every request and command read the code of all packages again, which took about 40 MB with every package on.
