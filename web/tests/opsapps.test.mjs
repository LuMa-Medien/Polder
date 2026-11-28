import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests: weitere Software nach Kategorien und Container nach Engine/Compose-Projekt (reine Logik).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { APP_CATEGORIES, containerPorts, containerState, engineLabel, groupApps, groupContainers } from '../js/opsdetail.js';

test('Weitere Software: nach Kategorien in fester Reihenfolge, Unbekanntes entfällt', () => {
  const g = groupApps([
    { category: 'runtime', name: 'Python 3', extensions: ['requests==2.32.3'] },
    { category: 'mail', name: 'Postfix' }, { category: 'mail', name: 'Dovecot' },
    { category: 'panel', name: 'Plesk' }, { category: 'games', name: 'Doom' }, null, { category: 'mail' },
  ]);
  assert.deepEqual(g.map((x) => x.key), ['panel', 'mail', 'runtime']);
  assert.deepEqual(g[1].items.map((a) => a.name), ['Dovecot', 'Postfix']);
  assert.equal(g[1].label, 'Mail');
  assert.ok(APP_CATEGORIES.every((c) => typeof c.label === 'string' && c.label));
  assert.deepEqual(groupApps(undefined), []);
});

test('Container: nach Engine und Compose-Projekt gruppiert, Ports ohne Host-IP', () => {
  const g = groupContainers([
    { engine: 'lxc', name: 'build01', state: 'running' },
    { engine: 'docker', name: 'solo', state: 'exited' },
    { name: 'alt', state: 'running' }, // älterer Agent: ohne Engine = Docker
    { engine: 'docker', name: 'shop-db-1', state: 'running', composeProject: 'shop' },
    { engine: 'docker', name: 'shop-web-1', state: 'exited', composeProject: 'shop' },
    { engine: 'docker', name: 'blog-1', state: 'running', composeProject: 'blog' },
    { engine: 'podman', name: 'grafana', state: 'running' },
  ]);
  assert.deepEqual(g.map((x) => x.label), ['Docker Compose · blog', 'Docker Compose · shop', 'Docker · einzeln', 'Podman', 'LXC']);
  assert.deepEqual(g[1].items.map((c) => c.name), ['shop-db-1', 'shop-web-1']);
  assert.equal(g[1].running, 1);
  assert.deepEqual(g[2].items.map((c) => c.name), ['alt', 'solo']);
  assert.equal(engineLabel(undefined), 'Docker');
  assert.equal(engineLabel('podman'), 'Podman');
  assert.equal(containerPorts([{ containerPort: 80, hostPort: 8080, proto: 'tcp' }, { containerPort: 53, hostPort: 53, proto: 'udp' }, { hostPort: 1 }]), '8080→80/tcp, 53/udp');
  assert.equal(containerPorts(null), '');
  assert.deepEqual(containerState({ state: 'stopped' }), { text: 'gestoppt', level: 'none' });
});
