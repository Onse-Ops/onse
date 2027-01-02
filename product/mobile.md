# Onse on a phone

Status: proposed 2027-01-01. For both editions: nothing here may depend on the edition.

## 1. Today

Measured on every page of both editions with sample data, in Russian (long words), at 390 × 844:

| Of 134 pages                              |     |
| ----------------------------------------- | --- |
| Something is cut off and can't be reached | 10  |
| A table is wider than the screen          | 48  |
| Buttons and links lower than 36 px        | 43% |
| Can be installed as an app                | no  |

What that means in use:

- **Lists hide what matters.** Transactions show the date and the entry number; the amount is off screen.
- **Everything starts too low.** Title, tabs, a description, buttons and five filters come before the first row.
- **The menu is one button in the top corner**, the hardest place to reach with a thumb.
- **Recording an expense**, the thing done most on a phone, asks for books and a date before the amount.

## 2. Goals

1. Installed on the home screen it looks and behaves like an app, in both editions, under the instance's own name.
2. Everyday work is comfortable with one hand: see balances, record an expense, sort the inbox, answer a payment, approve.
3. Every page works on a phone. Heavy tables (budget grid, payroll, consolidated P&L) can be read there; editing them stays better on a computer.
4. The desktop looks and works as it does now.

Not goals: an app in the stores, and working without a connection (§6).

## 3. The frame

Below 768 px:

- **Bottom bar**: four places and a **+** in the middle. It is built from `buildNavigation`, so permissions and modules already decide what is there: Home, Transactions, **+**, Inbox (with its count), Menu. Menu opens the whole navigation, with the books switcher, language and account.
- **+** opens what the person may record: expense, income, transfer.
- **Header**: the page's own title; above it only the way back from a record or a form, and the company the lists are narrowed to (changed in the menu). No breadcrumbs. Tabs scroll sideways and bring the active one into view.
- **Filters** fold into one button that says how many are set.
- **Sheets from the bottom** instead of centred dialogs. Short menus stay where they open, with rows high enough for a finger.
- Room for the notch and the home indicator (`env(safe-area-inset-*)`).
- Touch targets at least 44 px on a touch screen (`pointer: coarse`), so a laptop keeps its density.

## 4. Lists and tables

One shared way, so that 50 files don't each invent one:

- **Records** (transactions, payments, accounts, invoices, people, files…): each row becomes a line with what it is and the amount on the right, and a second line of details; the whole line opens it. It is the same table: `<Table phone="lines">`, and each cell says its role once (`title`, `amount`, `detail`, `status`, `actions`, `group`, `select`, `hidden`).
- **Reports** (P&L, net worth, funding): the first column stays in place; the phone shows the figure and one comparison, chosen with a switch.
- **Grids** (budget, forecast, payroll): scroll sideways with the first column in place, and say so at the edge.

## 5. Recording

Expense and income, in this order: the **amount** with a number pad; the **category**, the six this person uses most as buttons; a description, which may stay empty (then it is the payee or the category); a **photo of the receipt**. Books, account and date are filled in from this person's latest entries and today, and folded into one line that opens when something is missing or wrong. It is the form of the computer in another order, with the same checks; a computer keeps its own order.

- The photo is saved with the entry or not at all. It is made smaller on the phone first, which also leaves out where it was taken.
- **Recorded once**: on a weak connection the answer can get lost after the entry was saved. Every form has a key, and the same form sent again shows the entry instead of recording a second one. When something was changed in between, the person is told that the earlier version is what was saved.

## 6. Installing it (PWA)

- **Manifest** served by the app, not a static file: name and language of the instance, start at the dashboard, shortcuts to record an expense and to open the inbox. Icons, with a maskable one; colours for light and dark.
- **Service worker**, as small as possible: it shows a page of ours when there is no connection, and carries that page in itself. **It stores nothing.** Program files need no help: their names change with every version and the browser keeps them for a year. A test checks this.
- **Nothing of the books stays after signing out**, on a phone or a computer (`KeepNothingInBrowser`): pages and files are sent with `no-store`, and the page data Inertia keeps in the browser history is encrypted with a key that is deleted on signing out; other open tabs go to the sign-in page. Checked in Chrome, by going back after signing out and by searching its files for a name; without this both found it. Two limits: files a person downloads stay, and over plain http the browser can't encrypt, so the history can be read until the tab is closed.
- **A new version** is taken over with the next tap: Inertia reloads the page when the program files have changed.
- **Without a connection** a tap says so and leaves the page as it is, with what was typed.
- **Settings → Install the app**: how to do it on iPhone and Android.
- Browsers allow this only over **https** (or on localhost). Onse Home on a home network over plain http can be added to an iPhone's home screen, but Android installs only a shortcut. The guide gets a step for free https inside Tailscale.

## 7. Notifications (last, separate)

Push messages for what is already emailed: a payment that may be blocked, something to approve, the daily digest. Each person turns them on per device. The text shown on a locked screen has no amounts. Needs https. The message passes through Apple's or Google's push service, encrypted.

## 8. Staying that way

`npm run check:mobile` opens every page of both editions at 340 and 390 px and fails when something is cut off, when a page outside a short list of grids scrolls sideways, or when the script of a page breaks. It took 15 seconds for 134 pages in a trial. It runs in CI.

## 9. Delivery

Each part is usable by itself, with a code review before merging.

| #   | What                                                                     |
| --- | ------------------------------------------------------------------------ |
| 1   | The phone check (§8), and the ten pages with something cut off           |
| 2   | The frame (§3): bottom bar, header, filters, sheets, touch targets       |
| 3   | Installing it (§6), with an access review of what stays on the phone     |
| 4   | Lists (§4) for everyday pages: transactions, payments, accounts, inboxes |
| 5   | Recording (§5)                                                           |
| 6   | The remaining lists, reports and grids                                   |
| 7   | Notifications (§7)                                                       |
