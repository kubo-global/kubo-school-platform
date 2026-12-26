# KUBO design system

Two layers. The **principles** come from where and how KUBO is used; they are fixed and
`php artisan kubo:design-check` holds the views to them. The **look** comes from the KUBO
brand guide (kubo.global); it is a matter of taste, lives in the tokens of
`resources/css/app.css`, and follows the brand as closely as the principles allow. Where
the two meet, the principle wins and the departure is listed below.

## Where KUBO is used

- **Bright rooms.** Classrooms and staff rooms are full of daylight, and screens are often
  turned down to save the battery. Dark text on a light background reads best there, and
  the effect grows with the light.
- **Cheap devices.** Mostly low-end Android phones and a few old laptops. Large blur
  filters and layered effects make them slow.
- **No internet.** The server is a Raspberry Pi in the school. A web font, a CDN script or
  an image from elsewhere never arrives.
- **Many kinds of readers.** English is a second language for most users, and confidence
  with computers varies a lot. Pupils use the student login.
- **Touch first, shared devices.** Fingers, sometimes dusty screens, one tablet passed
  around a class.
- **Black-and-white print.** Reports go through cheap printers. Meaning cannot live in
  colour alone.
- **Paper came first.** Mark books, registers and report books are what teachers know.
- **Many hands.** The code is written by a small team and by agents. A fixed set of parts
  keeps every new screen consistent.

## Principles

The target is **WCAG 2.2 AA**, with the GOV.UK Design System as the model for how plain a
service for everyone can be.

1. **Input follows the paper.** Where people enter data, the screen looks like the paper
   they already fill in: the same order, the same names, the same grouping. The mark book
   stays a mark book (pupils down, subjects across, "out of 25" under each subject), the
   result sheet stays the list on the classroom wall, and a form follows the register it
   replaces. Teachers recognise the page instead of learning it. Where a school has its
   own paper format, that format wins (see the per-school report types).
2. **Light by default.** White or the near-white canvas behind the work, ink for text. No dark pages.
3. **Nothing see-through, nothing blurred.** A surface has one solid colour, so its
   contrast is known.
4. **Big enough to hit and to read.** Body text is 16px, nothing is smaller than 14px.
   Buttons, fields and tappable rows are at least 48px tall.
5. **Say it in words.** Colour supports a word or an icon, it never carries the meaning
   alone. Errors say what to do next, next to the field.
6. **One way to do each thing.** One main button, one field, one focus ring. Use the
   component, do not restyle it.
7. **Works offline.** Fonts and every other asset are served by the school server.
8. **Calm motion.** Short transitions only, and none at all when the device asks for
   reduced motion.

## The look: the KUBO brand guide

KUBO is a project by Afrodidact and wears the same family: the four Afrodidact colours
(blue, red, yellow, green) and Work Sans, a shade brighter, with yellow instead of red as
the action colour. The platform follows kubo.global, so the website, the booklet and the
platform look like one product to a school.

**Colour roles**, as on kubo.global:

| Token | Value | Role |
|---|---|---|
| `brand-blue` | #4a76b9 | the brand: the logo, structure, navigation, selection |
| `brand-blue-dark` | #3a5d95 | blue text on white (links, secondary buttons) |
| `brand-yellow` | #ffcd31 | the action: the one main button of a screen, nothing else |
| `ink` | #0c0822 | text and headings |
| `ink-muted` | #5f5a69 | hints and secondary text |
| `canvas` | #fafbfc | the surface behind cards (the app's own, not the website's cream) |
| white | #ffffff | cards and fields |
| `gray-200` | | card edges |
| green, red | | proof and success; urgency, sparingly |

Never a second yellow element next to the main button: an alternative is a secondary
button. No new accent colours.

**Type.** Work Sans for everything, Sue Ellen Francisco is bundled
for the brand's handwritten notes, but no screen uses it yet: a scribbled arrow next to a
form reads as a joke, not as a way in. Both are bundled in `public/fonts`, the same files as
kubo.global, under the SIL Open Font License. Sizes in use are `text-sm` (14px, secondary
only), `text-base` (16px, body), `text-lg` and up for headings.

**Shape.** Cards are square, with a light grey edge and the soft brand shadow. Buttons have
10px corners, fields 8px.

**Focus.** A 3px brand-blue outline 2px away from the element, set once in `app.css` for
everything a keyboard reaches. Do not remove it with
`focus:outline-none` on new work.

### Where the platform departs from the brand, and why

- **Neutral surfaces instead of the website's cream.** A website is read like a page; a
  platform is worked in all day. On neutral white the grade colours and status labels
  show true, the screen matches the white printout, and the entry pages match the app
  behind them.
- **Error text is `red-700` (#a82627), not the brand red (#f14346).** The brand red is
  3.7:1 on white; text needs 4.5:1.
- **Field edges are `ink-muted`, not the brand's line colour.** That is 1.3:1 on white,
  too faint to see where to type; a field edge needs 3:1.
- **Nothing under 14px, body text at 16px.** The site's buttons are 14.7px; a 48px button
  with 16px text is easier to hit and to read on a phone.
- **The app's own blue is still #3d5494** (the Afrodidact slate blue, mapped onto
  Tailwind's `indigo`). The entry pages use the brand blue; bringing the rest of the app
  over is a separate change.

## Components

| Component | What it is |
|---|---|
| `<x-button>` | The one button. `variant="primary"` (default) is the yellow main action of a screen, `secondary` a white alternative with a blue edge, `danger` removes something. 48px, 16px bold, sentence case. |
| `<x-input>` | A text field. White, an `ink-muted` edge, 48px, 16px (which also stops phones from zooming). `:invalid="true"` gives a thick red edge; pair it with a message. |
| `<x-label>` | A field label, 16px semibold ink, above the field. |
| `<x-entry>` | The school's front door: every page before you are in (log in, student login, set a password, install). On a laptop the school's photo fills the left half and the door is on the right; on a phone the photo is a picture at the top. The crest and the name sit side by side above the work (not a cover photo with a crest over its edge, which reads as a social profile), KUBO small at the foot. The login asks "Who's logging in?" with two equal answers, Staff and Pupil. Staff type their name: names show only after two letters (the start of any name), at most six, so the door never lays out the whole staff list; they choose themselves, then type a password or PIN. Pupils go to their grade, class and name. Every step has Back at the top. The yellow Log in is the only main button. The photo and the crest come from Settings, `kubo:school-photo` and `kubo:school-logo`, or the school file for `kubo:install`, and are served by the school server. |

A screen has at most one primary button. Errors appear under the field they belong to,
in `red-700` with `role="alert"`, and the field gets `aria-invalid`.

The mark book (`pages/scorebook/_mark-book`) is the exception: its fields are the cells of a
table, so the reason stands in a small message right above the wrong cell and no row moves.
Its styles are the `.markbook` rules in `app.css`.

## The check

```bash
php artisan kubo:design-check          # each rule, its count, the worst files
php artisan kubo:design-check --json   # the same for an agent; exit 0 clean, 1 broken
```

The rules and their baselines are in `config/design.php`:

- **offline** (0): no fonts, scripts or styles from the internet.
- **blur** (0): no blur filters.
- **see-through** (a baseline): no translucent white surfaces or fields.
- **near-black** (a baseline): no near-black surfaces; the main action is yellow.
- **small-text** (a baseline): no text under 14px.
- **off-palette** (a baseline): no colour families outside the palette.
- **contrast**: each listed token pair keeps its ratio, so a change of taste in the
  tokens cannot break a principle unnoticed.

A baseline is a ratchet. The count may fall, never rise. When a change brings a count
under its baseline, lower the baseline in the same change. `DesignSystemTest` runs the
check, so CI fails on a rise.

## Moving the rest of KUBO over

The entry pages are done. The rest of the app moves page by page, each change small
enough to check on a phone. When a page is touched anyway, bring it onto the components
and lower the baselines. The biggest counts are the Settings screens, the curriculum
mapper and the exercise creator.
