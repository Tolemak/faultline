[↑ Index](../README.md#docs) · [Polska wersja](status-bar.pl.md)

# Status bar

`assets/tolemak-bar/tolemak-bar.js` is the shared status bar for all Tolemak apps: a `<tolemak-bar>` element with `<tolemak-field>` children.

- Plain custom elements with no dependencies, so the same file works in React, Twig and static pages.
- Colors come from the host page through `--tb-*` custom properties.
- Styles are constructed stylesheets instead of `<style>` tags, so the bar also works under a strict `style-src` CSP.
- `langList()` is a method, not a getter: React 19 assigns attributes as properties when the element has one of that name.
- Apps with their own theme state cancel the `tolemak-theme` event and apply the theme themselves; otherwise the bar sets `data-theme` and stores the choice in `localStorage`. With storage disabled the choice lasts until reload.
- Language needs the app's own translations, so the bar only announces the choice.
