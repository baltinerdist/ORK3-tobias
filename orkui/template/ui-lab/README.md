# UI Lab (temporary)

A preview of UI improvements over the real ORK pages, for review only. It loads when `ENVIRONMENT=DEV`, and never on production or staging.

## Look at it

1. Run the ORK locally as usual and log in.
2. Use the **UI Lab** button at the bottom right. All 36 ideas start switched on. **Only the new ones** shows the latest 16.
3. **Show original** flips the whole page back and forth.
4. Tick or untick ideas. Each one links to pages where it shows, and your choices carry between pages.
5. **Copy my picks** gives a keep/drop list to paste into a reply. **All tips reviewed** lists every tip and what was decided.

## What it is based on

- [uidesign.tips UI tips](https://www.uidesign.tips/ui-tips) (39) and [UX tips](https://www.uidesign.tips/ux-tips) (27)
- [Adham Dannaway, 16 UI design tips](https://www.adhamdannaway.com/blog/ui-design/ui-design-tips)
- [UX Planet, 30 practical tips](https://uxplanet.org/30-practical-tips-for-effective-user-interface-design-59e1e46ac370)

"No text under 12px" and "Works from the keyboard" came from checking the ORK itself, not from the articles.

## How it works

| File | Purpose |
| --- | --- |
| `inventory.js` | The ideas and the reviewed tips |
| `ui-lab.css` | Styles, each limited to `html.uix-<id>` |
| `ui-lab.js` | The panel, plus changes that need script |
| `ui-lab-more.js` | Script for the second batch |

The ideas target the pages in use today, not the old `Admin/player`-style forms.

This is not production code. It overrides styles from outside, where a real change would edit the tokens, `revised.css`, `orkui.css` and the templates.

## Remove it

Delete this folder and the `ui-lab` block in `orkui/template/default/default.theme`.
