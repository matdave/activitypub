import React from 'react';
import Link from '@docusaurus/Link';
import Layout from '@theme/Layout';
import styles from './index.module.css';

const docs = [
  {
    to: '/docs/intro',
    title: 'Introduction',
    description: 'What the extra does today — the status table, the moving parts and the spec links.',
  },
  {
    to: '/docs/installation',
    title: 'Installation',
    description: 'Install the transport, attach the opt-out TV, first run, and upgrading.',
  },
  {
    to: '/docs/configuration',
    title: 'Configuration',
    description: 'Every activitypub.* system setting, its default, and what breaks if it is wrong.',
  },
  {
    to: '/docs/publishing',
    title: 'Publishing',
    description: 'How a resource becomes a post — events, attribution, the opt-out TV, the caveats.',
  },
  {
    to: '/docs/backfill',
    title: 'Backfill',
    description: 'Resources published before installation: snippet, CLI, cursors, and repairs.',
  },
  {
    to: '/docs/federation',
    title: 'Federation',
    description: 'The endpoint map, the JSON shapes, HTTP signatures, delivery and the inbox matrix.',
  },
  {
    to: '/docs/consuming',
    title: 'Consuming',
    description: 'What arrives at your inbox: storage, collections, mentions, and the moderation stance.',
  },
  {
    to: '/docs/manager',
    title: 'Manager',
    description: 'The four tabs — Actors, Followers, Inbound, Activities — and the known UI warts.',
  },
  {
    to: '/docs/development',
    title: 'Development',
    description: 'Repo layout, the test harnesses, the GPM build, the naming convention, contributing.',
  },
  {
    to: '/docs/roadmap',
    title: 'Roadmap',
    description: 'What is not implemented yet, and the known technical debt.',
  },
];

function DocCard({ to, title, description }) {
  return (
    <Link to={to} className="card shadow--md margin-bottom--md">
      <div className="card__header">
        <h3>{title}</h3>
      </div>
      <div className="card__body">
        <p>{description}</p>
      </div>
    </Link>
  );
}

export default function Home() {
  return (
    <Layout
      title="MODX ActivityPub"
      description="ActivityPub federation for MODX 3 — posts, followers, replies, likes and shares">
      <main className={styles.landing}>
        <header className="container margin-vert--lg text--center">
          <h1>MODX ActivityPub</h1>
          <p className="hero__subtitle">
            Turns a MODX 3 site into an ActivityPub server: your resources federate
            as posts, remote servers can follow your users, and replies, likes and
            shares are collected and counted.
          </p>
          <div className="margin-top--md">
            <Link className="button button--primary button--lg margin-right--sm" to="/docs/intro">
              Read the docs
            </Link>
            <Link className="button button--secondary button--lg" to="/docs/installation">
              Get started
            </Link>
          </div>
          <p className="margin-top--md">
            Requires PHP ≥ 8.1 and MODX 3.x. Version 0.1.0.
          </p>
        </header>
        <section className="container">
          <div className="row">
            {docs.map((doc) => (
              <div className="col col--6" key={doc.to}>
                <DocCard {...doc} />
              </div>
            ))}
          </div>
        </section>
      </main>
    </Layout>
  );
}
