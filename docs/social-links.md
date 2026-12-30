# Tagged links for social posts

Use these links wherever the site is shared, so that the admin
**Analytics → Visit Sources** page can tell which channel brought each visit
and each booking, quote request or custom request.

Book Now: `https://safarizanguven.com/book.php`. The same tags work on any page,
for example the home page (`https://safarizanguven.com/?utm_source=...`) or the
custom form (`https://safarizanguven.com/?utm_source=...#customize`). To link to
one package, add `&package_id=ID` on Book Now.

| Where | Link |
|---|---|
| Instagram bio | `https://safarizanguven.com/book.php?utm_source=instagram&utm_medium=social&utm_campaign=booknow&utm_content=bio` |
| Instagram reel or post | `https://safarizanguven.com/book.php?utm_source=instagram&utm_medium=social&utm_campaign=booknow&utm_content=reel` |
| Instagram story | `https://safarizanguven.com/book.php?utm_source=instagram&utm_medium=social&utm_campaign=booknow&utm_content=story` |
| TikTok bio | `https://safarizanguven.com/book.php?utm_source=tiktok&utm_medium=social&utm_campaign=booknow&utm_content=bio` |
| YouTube description | `https://safarizanguven.com/book.php?utm_source=youtube&utm_medium=social&utm_campaign=booknow&utm_content=description` |
| Facebook post | `https://safarizanguven.com/book.php?utm_source=facebook&utm_medium=social&utm_campaign=booknow&utm_content=post` |
| WhatsApp message or status | `https://safarizanguven.com/book.php?utm_source=whatsapp&utm_medium=chat&utm_campaign=booknow` |
| Email newsletter | `https://safarizanguven.com/book.php?utm_source=newsletter&utm_medium=email&utm_campaign=booknow` |
| Partner or agent site | `https://safarizanguven.com/book.php?utm_source=PARTNERNAME&utm_medium=referral&utm_campaign=booknow` |

The old AFCON 2027 links (`/afcon-2027.php?...`) still work: they forward to
Book Now with their tags.

## Rules

- Use one `utm_campaign` per campaign (for example `booknow`, or a season
  name), and keep it the same on every link of that campaign.
- Use only letters, numbers, `-`, `_` and `.` in the values. The site lower-cases
  values and **drops** any value with other characters, so a typo becomes "direct".
- To tell two posts apart, change only `utm_content` (for example `reel-lions`,
  `reel-stadium`).
- Link shorteners are fine as long as they keep the full link, with its query.

## How the site uses them

- The source is remembered for the rest of that browser visit, including
  redirects, and is saved on the booking, quote request or custom request the visit produces.
  It is never taken from the form itself.
- Each visit counts once. Bots and signed-in staff are not counted. No IP
  address is stored with the visit.
- A visit that comes back later in a new browser session, without a tagged link,
  counts as "direct".
