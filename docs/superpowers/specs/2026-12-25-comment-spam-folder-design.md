# Comments in the spam folder: design

Status: built for review. Not released. Ben decides on the defaults below.

## The problem

Zero Spam refuses a detected comment and saves nothing. When the check is
wrong, a real comment is lost and nobody knows. Nothing measures wrong blocks.
A typical reporting site would hold about 3 comments or form messages a month
(measured 2026-12-26), so a folder is small enough to look through.

## Decisions

| Question | Decision | Why |
|---|---|---|
| Where | WordPress's own spam folder | Owners know it, and it has "Not spam", bulk actions and permissions already |
| Default | On, for new and updated sites | The people who lose comments today are on existing sites. It can be turned off with one switch, and a network can lock it |
| What the commenter sees | A page: "Comment received. It is waiting for a check." (200) | WordPress alone would send them back to the post with the comment missing. A person has to know, and does not need to send it again. A bot learns no more than from today's block page |
| After "Not spam" | The status the site's own rules would have given | Published at once, or pending where the site approves by hand. This is WordPress's own mechanism (`_wp_trash_meta_status`) |
| What counts | A moderator restores a marked comment, once | The mark is deleted in the same step. "Not spam", the edit screen and REST all count. A script without a user does not |
| Several failed checks | One in the total, one for each check | Each of those checks was wrong |
| Restored without a moderator | Pending, never published | Akismet can restore spam from a webhook, without a user. The owner has not looked at it |
| The same comment sent again | Accepted when it passes the checks; it replaces the held copy after it is saved | WordPress would answer "Duplicate comment". A second try worked before this change |
| Expiry | Up to 30 days, on core's daily clean-up event | Core deletes old trash, never old spam. Only marked comments that are still spam are deleted |
| Floods | At most 100 held in 24 hours, then the block page | About four times the busiest site's daily average (26). At most about 3,000 comments exist at once, each up to 20,000 bytes (60 MB at worst). Nothing is deleted early, and a person caught in a flood is told |

## Not in this piece

Form plugins, logins, registrations, checkouts, an email about held comments,
and sharing the counts.

## Limits

- Requests that arrive at the same moment can pass the daily limit by a few.
- During a flood a real comment can still be refused, with the block page. One
  patient bot can cause that by using up the day's 100 places.
- "Undo" right after "Not Spam" leaves the count one too high, and the comment
  goes back as ordinary spam, which Zero Spam does not delete.
- Another anti-spam plugin can delete held comments sooner. Akismet deletes all
  spam after 15 days.
- A second try within 15 seconds is refused by WordPress's flood check. The held
  copy stays.
- Pingbacks and trackbacks were refused before when the browser check is on.
  They are now held, with a reason of their own.
- WooCommerce shows product reviews on its own screen, without the reason column.
