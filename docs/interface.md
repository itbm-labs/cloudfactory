# Theme and language of the web panel

Each user of the web panel can choose a theme and a language. The brand of the user gives the
default values. Refer to [White label](architecture.md#white-label) for the brands.

The web panel translates only some pages for now. Refer to [translations.md](translations.md).

## Themes

The panel has these themes:

- **System**: the panel uses the setting of the device of the user, light or dark.
- **Light**
- **Dark**

To select a theme:

1. In the main menu, select the user menu (the three dots next to your name).
2. Select **System**, **Light** or **Dark**.

The panel shows the theme at once and saves it for your user. The user menu shows "(default)"
next to the default of the brand. To use the default of the brand again, select the theme with
"(default)". The main menu, the terminal and the log view are dark in the two themes.

### How the panel shows the dark theme

- Each colour of the panel is a token in `web/src/styles/app.css`. The first block has the
  colours of the light theme. The block `[data-theme="dark"]` has the colours of the dark theme.
  A test fails when a rule of `app.css` has a colour that is not a token. The two blocks also
  apply to an element with the attribute `data-theme`, for example the preview of a brand.
- The border of a field (`--field-border`) has a contrast of 3:1 or more on each surface, in
  the two themes. A test checks this contrast.
- `web/src/lib/theme.ts` sets the attribute `data-theme` of the page to `light` or `dark`. For
  **System**, it follows the setting of the device, also when the setting changes.
- The browser keeps a copy of the theme of the last user. `web/public/theme.js` reads the copy
  before the page shows, so that a dark page does not show light first. Before the panel has
  the data of the user, for example on the sign-in page, it uses this copy. If there is no
  copy, it uses the default theme of the brand of the domain. The browser also keeps a copy of
  this default, for the time before the panel gets the brand.
- The colour of a brand must have a contrast of 4.5:1 with white text. Such a colour can be
  too dark to see on a dark surface. In the dark theme, `web/src/components/Brand.tsx` uses a
  lighter tint of the colour:
  - Buttons: the first tint that has a contrast of 3:1 with the dark surface. White text on
    the tint keeps a contrast of 4.5:1.
  - Links and text: the first tint that has a contrast of 4.5:1 with the dark surfaces.
- The brand form shows the brand in the light theme and in the dark theme.

## Languages

The panel has these languages:

- English (`en`)
- German (`de`): a pilot. Some parts of the panel are in German. The other parts are in
  English. Refer to [translations.md](translations.md#languages).

The panel keeps a language as a language tag (BCP 47).

To select a language:

1. In the main menu, select the user menu (the three dots next to your name).
2. Under **Language**, select the language.

The panel shows the language at once and saves it for your user. The user menu shows
"(default)" next to the default language. To use the default again, select the language with
"(default)". Refer to [translations.md](translations.md) for how to translate the panel.

## The value that the panel uses

The panel uses the first value that is set:

1. The choice of the user.
2. The default of the brand of the user. The administrator sets the defaults of the default
   brand in **Settings > Brand**. A reseller sets the defaults of its own brand on the page
   **Brand**. The customers of a reseller get the defaults of the brand of the reseller. They
   do not get the defaults of the default brand.
3. The built-in value:
   - Theme: **System**.
   - Language: the language of the browser, when the panel has it. If the panel does not have
     it, the panel uses English.

Before the sign-in, the panel does not know the user. The sign-in page uses the theme and the
language of the last user in this browser, because the browser keeps a copy of them. If there
is no copy, it uses the defaults of the brand of its domain. Refer to
[How the panel shows the dark theme](#how-the-panel-shows-the-dark-theme).

## API

- `GET /api/v1/me` gives the choices of the user in `interface.theme` and `interface.locale`. A
  null value means the default of the brand. The defaults are in `brand.theme` and
  `brand.locale`.
- `PATCH /api/v1/me/interface` changes the choices of the user. A field that the request does
  not have stays the same. A null value removes the choice. Only a sign-in session of the user
  can change the choices. An API token and a support session cannot change them. In a support
  session, the user menu does not show the themes and the languages.
- `GET /api/v1/brand` gives the defaults of the brand of the sign-in page.
- `PUT /api/v1/brand/default` changes the defaults of the default brand, with the fields `theme`
  and `locale`. Only an administrator can change them.
- `PATCH /api/v1/customers/{id}` changes the defaults of the brand of a reseller, with the
  fields `branding.theme` and `branding.locale`.

The API accepts only the themes and the languages of the panel. For another value, the API
gives the status 422.
