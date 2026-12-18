// @ts-check

// The canonical "docs + website" layout: the Markdown content lives in ../docs
// at the repository root, this folder only carries the site scaffolding.
// Point `url`/`baseUrl` at the real deploy target when the site is deployed.

/** @type {import('@docusaurus/types').Config} */
const config = {
  title: 'MODX ActivityPub',
  tagline: 'ActivityPub federation for MODX 3 — posts, followers, replies, likes and shares',
  favicon: 'img/favicon.svg',

  // Adjust to the deployment target before running `docusaurus deploy`.
  url: 'https://matdave.github.io',
  baseUrl: '/activitypub/',

  onBrokenLinks: 'throw',
  onDuplicateRoutes: 'throw',
  markdown: {
    hooks: {
      onBrokenMarkdownLinks: 'throw',
    },
  },

  i18n: {
    defaultLocale: 'en',
    locales: ['en'],
  },

  presets: [
    [
      'classic',
      /** @type {import('@docusaurus/preset-classic').Options} */
      ({
        docs: {
          // The repository-root docs/ folder is the single source of the
          // Markdown content; it renders under the /docs route.
          path: '../docs',
          routeBasePath: 'docs',
          sidebarPath: './sidebars.js',
          editUrl: 'https://github.com/matdave/activitypub/edit/main/docs/',
          showLastUpdateTime: false,
        },
        blog: false,
        theme: {
          customCss: './src/css/custom.css',
        },
      }),
    ],
  ],

  themeConfig:
    /** @type {import('@docusaurus/preset-classic').ThemeConfig} */
    ({
      navbar: {
        title: 'MODX ActivityPub',
        items: [
          { to: '/docs/intro', label: 'Docs', position: 'left' },
          {
            href: 'https://github.com/matdave/activitypub',
            label: 'GitHub',
            position: 'right',
          },
        ],
      },
      footer: {
        style: 'dark',
        copyright: `MODX ActivityPub — released under the terms of the repository license.`,
        links: [
          {
            title: 'Docs',
            items: [
              { label: 'Introduction', to: '/docs/intro' },
              { label: 'Installation', to: '/docs/installation' },
              { label: 'Configuration', to: '/docs/configuration' },
              { label: 'Publishing', to: '/docs/publishing' },
            ],
          },
          {
            title: 'Reference',
            items: [
              { label: 'Backfill', to: '/docs/backfill' },
              { label: 'Federation', to: '/docs/federation' },
              { label: 'Consuming', to: '/docs/consuming' },
              { label: 'Manager', to: '/docs/manager' },
            ],
          },
          {
            title: 'Project',
            items: [
              { label: 'Development', to: '/docs/development' },
              { label: 'Roadmap', to: '/docs/roadmap' },
              {
                label: 'GitHub',
                href: 'https://github.com/matdave/activitypub',
              },
            ],
          },
        ],
      },
    }),
};

module.exports = config;
