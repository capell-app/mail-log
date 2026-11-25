Someone tells you the password reset never arrived, and you need to know if your site sent it. This keeps a record of every email the site sends, so you can look it up in the admin and see what happened to it.

Each email gets a line with its subject, the part of the site that sent it, the time and how far it got. If your developer connects Postmark delivery reports, you also see if each email was delivered, bounced or marked as spam. A bounce shows its reason. When an email fails before it leaves your server, the reason is kept too.

The text of a sent email is never stored. Addresses are kept only as a code, so the list never shows who an email went to. Messages the circuit breaker holds back are kept encrypted until an administrator decides. You can still find every email sent to one person by typing their full address into the filter, and a privacy request for that person exports or deletes their entries.

Only global administrators with the right permission can open the list, which is read-only. Entries are kept for 90 days by default. Change that in the settings. Old entries are removed by a daily clean-up, which needs the scheduler running on your server.
