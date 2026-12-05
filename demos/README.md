# Tina4 PHP demos

The demos are not part of this repository or of the `tina4stack/tina4php` package. They live in one
repository, with a folder for each framework:

- All demos: https://github.com/tina4stack/tina4-demos
- PHP demos: https://github.com/tina4stack/tina4-demos/tree/main/php

Each demo (REST API, ORM, Auth, Queue, Templates, Database, the error overlay and any added
since) is a standalone app in its own folder, with a short README that says what it shows and
which routes to try.

## Download

Clone the whole repository:

```bash
git clone https://github.com/tina4stack/tina4-demos.git
cd tina4-demos/php
```

Or fetch only the `php/` folder with a sparse checkout (git 2.25 or later):

```bash
git clone --filter=blob:none --sparse https://github.com/tina4stack/tina4-demos.git
cd tina4-demos
git sparse-checkout set php
cd php
```

To fetch a single demo, name its folder instead, for example
`git sparse-checkout set php/auth`.

## Run a demo

```bash
cd auth
tina4 serve
```

Then open the URL `tina4 serve` prints. The `tina4` CLI is at https://github.com/tina4stack/tina4.

## The gallery moved here

Up to 3.13.170 the framework shipped these demos as a gallery in `Tina4/gallery/`, with a
**Try It** button on the welcome page that copied a demo into your project's `src/`. Since
3.13.171 the framework ships no demo code, and the welcome page links to the demos repository
instead.

If you deployed a gallery demo into `src/`, delete it: `src/routes/gallery_page.php`, `src/routes/api/gallery_*.php` and `src/templates/gallery_page.twig`. A deployed demo route file calls `Router::galleryRoutes()`, which no longer exists, so leaving one in `src/` stops the app at boot. A demo that used a database
may also have left a `data/gallery*.db` file.
