# Legaci Installer

Creates [Legaci](https://github.com/legaciphp/framework) apps from the command line:

```bash
composer global require legaci/installer
legaci new shop
```

Make sure Composer's global `vendor/bin` is on your `PATH`; `composer global config bin-dir --absolute` prints where it is.

`legaci new shop` creates the API from [`legaci/legaci`](https://github.com/legaciphp/legaci) in `shop/`, names it "Shop" in `.env`, creates its SQLite database, adds a demo user and prints its password, and makes a first Git commit. Then:

```bash
cd shop && php legaci serve
```

## With a Nuxt frontend

```bash
legaci new shop --nuxt
```

puts the API in `shop/backend` and the [Nuxt starter kit](https://github.com/legaciphp/nuxt) in `shop/frontend`, one repository for both. It installs the kit's packages and generates its typed API client from your new API, so `npm run sdk` in `frontend/` regenerates it after you change the API. Start each in its own terminal, then open http://localhost:3000 and sign in with the demo user:

```bash
cd shop/backend && php legaci serve
cd shop/frontend && npm run dev
```

It needs Node.js 22.22, 24.15, or 26 and later, and Git.

## Options

| Option | What it does |
| --- | --- |
| `--nuxt` | Add the Nuxt starter kit, as above |
| `--dev` | Use the `main` branches of the framework, the starter, and the kit instead of their releases |
| `--no-git` | Don't start a Git repository |
| `-v` | Show what Composer and npm print |

`legaci new` makes the app; inside it, `php legaci` is the app's own tool, for `migrate`, `route:list`, `make:module`, and the rest.

## License

MIT
