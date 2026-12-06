# Translations of the web panel

The web panel shows its texts in the language of the user. Refer to
[Theme and language of the web panel](interface.md) for how the panel selects the language.

## Languages

| Language | Tag | Catalogues |
| --- | --- | --- |
| English | `en` | None. The texts in the source code are the English texts. |
| German | `de` | `web/src/locales/de/`. German is a pilot. |

The panel translates the files in `web/src/i18n/migrated.txt`. The other pages show English.
These texts are also in English:

- The texts that the API sends, for example error messages, the names of jobs and
  notifications.
- The error messages that the panel makes, for example when the API does not answer, when a
  passkey does not work or when a single sign-on does not work.
- The details of the search results, for example "Domain of example.com".
- Dates, numbers and relative times, for example "3 days ago".

The panel does not translate names, for example the names of customers and the titles of the
pages of plugins.

## How the translations work

- The panel uses i18next and react-i18next with the ICU message format
  (`web/src/i18n/index.ts`).
- The key of a text is the English text, for example `t("Sign in")`.
- A text with a value has an ICU argument, for example
  `t("Sign in with {name}", { name })`.
- A text with a number has an ICU plural, for example
  `t("{count, plural, one {# server} other {# servers}}", { count })`.
- A text with a tag, for example `<strong>`, uses the component `Trans`.
- Each source file has its own catalogue in each language:
  `web/src/locales/<tag>/<file name>.json`. For example, the German texts of
  `web/src/pages/LoginPage.tsx` are in `web/src/locales/de/LoginPage.json`. The file gives the
  name of its catalogue to `useT()`. Thus two pull requests that translate two files do not
  change the same file.
- The menu of each role is in `web/src/lib/roles.ts`, so its texts are in the catalogue
  `roles`.
- When a catalogue does not have a text, the panel shows the English text. An empty text in a
  catalogue is also not translated.
- The panel loads the catalogues of a language when it changes to the language. Until then,
  it shows English.
- The `<html>` element keeps `lang="en-GB"`, because most pages are in English. Each
  translated part has the language of the user: `lang={usePageLang()}`. An English text in a
  translated part has `lang={ENGLISH}`, for example a text that the API sends. The messages of
  `FormError` and `Field` (`web/src/components/ui.tsx`) have `lang={ENGLISH}`.

## Translate a file

1. In the file, get the translate function with `useT("<file name>")`. Write each text with
   `t()`. Write a text with a tag with `Trans`.
2. Put `lang={usePageLang()}` on the root element of the translated part.
3. Put `lang={ENGLISH}` on each English text in the translated part, for example a text that
   the API sends.
4. Add the file to `web/src/i18n/migrated.txt`, in alphabetical order.
5. For each language, make the catalogue `web/src/locales/<tag>/<file name>.json`. Use each
   English text as a key, and the translation as its value. Put the keys in alphabetical order.
6. Run the test: `npx vitest run src/i18n/i18n.test.ts` in `web/`.

The test `web/src/i18n/i18n.test.ts` fails when one of these conditions is true:

- A catalogue has a key that its source file does not have.
- The keys of a catalogue are not in alphabetical order.
- A translation does not have the same ICU arguments and tags as the English text.
- A file in `migrated.txt` has a text in JSX or in an attribute such as `aria-label`, with
  no `t()`. The test does not find each such text, so examine the file too.

When you change an English text, change its key in each catalogue. If you do not, the panel
shows the new English text in all languages.

Use the formal form ("Sie") in German.

When each page is in `migrated.txt`, set the language of the user on `<html>`. Then remove the
`lang={usePageLang()}` attributes.

## Add a language

1. Add the language to `LANGUAGES` in `web/src/i18n/index.ts`, in the alphabetical order of
   the tags. Write the name of the language in the language.
2. Add the tag to `InterfacePreferences::LOCALES` in
   `api/app/Services/InterfacePreferences.php` and to the schema `Locale` in
   `openapi/openapi.yaml`, in alphabetical order.
3. Make the directory `web/src/locales/<tag>/` with the catalogues.
4. Add the language to the list in [interface.md](interface.md#languages) and to the table in
   this document.
