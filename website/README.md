# ActivityPub documentation site

The Docusaurus v3 scaffolding for the MODX ActivityPub documentation. The Markdown content lives one level up in [`../docs/`](../docs/intro.md); this config mounts it under the `/docs` route (`docs.path: '../docs'`).

```sh
npm install
npm run build   # static build into build/
npm run serve   # preview the build locally
npm run start   # dev server with live reload
```

Docusaurus v3 needs Node >= 18. Nothing in here ships with the MODX transport.
