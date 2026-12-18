[↑ Indeks](../README.pl.md#dokumentacja) · [English version](status-bar.md)

# Pasek statusu

`assets/tolemak-bar/tolemak-bar.js` to wspólny pasek statusu wszystkich aplikacji Tolemak: element `<tolemak-bar>` z dziećmi `<tolemak-field>`.

- Zwykłe custom elements bez zależności, więc ten sam plik działa w React, Twig i na stronach statycznych.
- Kolory pochodzą ze strony hosta przez własne właściwości `--tb-*`.
- Style to constructed stylesheets zamiast tagów `<style>`, więc pasek działa też przy restrykcyjnym CSP `style-src`.
- `langList()` jest metodą, nie getterem: React 19 przypisuje atrybuty jako właściwości, gdy element ma właściwość o tej nazwie.
- Aplikacje z własnym stanem motywu anulują zdarzenie `tolemak-theme` i same stosują motyw; w przeciwnym razie pasek ustawia `data-theme` i zapisuje wybór w `localStorage`. Przy wyłączonym storage wybór trwa do przeładowania.
- Język wymaga tłumaczeń aplikacji, więc pasek tylko ogłasza wybór.
