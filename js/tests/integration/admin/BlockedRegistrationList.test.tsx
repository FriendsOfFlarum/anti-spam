import { jest } from '@jest/globals';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import mq from 'mithril-query';
import flatten from 'flat';
import jsYaml from 'js-yaml';
import fs from 'fs';
import { extend } from '../../../src/admin';
import BlockedRegistrationList from '../../../src/admin/components/BlockedRegistrationList';
import RequestError from 'flarum/common/utils/RequestError';

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
const requestError = (status: number) => new RequestError(status, null, {} as any, {} as any);

beforeAll(() => {
  bootstrapAdmin({
    extensions: { 'fof-anti-spam': { id: 'fof-anti-spam', version: '1.0.0', extra: { 'flarum-extension': { title: 'Anti Spam' } } } as any },
    settings: { extensions_enabled: JSON.stringify(['fof-anti-spam']) },
    dbDriver: 'sqlite',
  });

  app.translator.addTranslations(flatten(jsYaml.load(fs.readFileSync(new URL('../../../../locale/en.yml', import.meta.url), 'utf8')) as object));

  extend.forEach((extender) => extender.extend(app, { name: 'fof-anti-spam', exports: {} }));

  app.boot();
});

let find: any;

function records(total: number, ids: string[]) {
  app.store.pushPayload({
    data: ids.map((id) => ({
      type: 'blocked-registrations',
      id,
      attributes: {
        ip: '192.0.2.' + id,
        email: `spam${id}@example.com`,
        username: `spam${id}`,
        attemptedAt: '2026-12-01T10:00:00+00:00',
        reasons: JSON.stringify({ reasons: ['blacklisted'], context: {} }),
      },
    })),
  });

  return Object.assign(
    ids.map((id) => app.store.getById('blocked-registrations', id)),
    { payload: { meta: { page: { total } } } }
  );
}

async function list() {
  let instance!: BlockedRegistrationList;
  const out = mq(BlockedRegistrationList, { oninit: (vnode: any) => (instance = vnode.state) });

  await flush();
  out.redraw();

  return Object.assign(out, { instance: () => instance });
}

beforeEach(() => {
  find = jest.spyOn(app.store, 'find').mockResolvedValue(records(2, ['1', '2']) as any);
});

afterEach(() => {
  jest.restoreAllMocks();
});

test('a policy block shows its reason even without a StopForumSpam lookup', async () => {
  const attempts = records(1, ['99']);
  attempts[0]!.pushAttributes({ reasons: JSON.stringify({ reasons: ['policy'], context: {} }), sfsData: '{}' });
  find.mockResolvedValueOnce(attempts);
  const out = await list();

  expect(out.first('.BlockedRegistrations-summaryReasons').textContent).toBe('Custom registration policy');
  out.click('.BlockedRegistrations-summary');
  expect(out.first('.BlockEvidence-reasons .BlockEvidence-reason').textContent).toBe('Custom registration policy');
  expect(out).not.toHaveElement('.BlockEvidence-policyExplanation');
});

test.each(['{}', '{"success":false}', '{"success":true,"email":{"blacklisted":true}}'])(
  'a policy explanation is plain text in the details with SFS data %s',
  async (sfsData) => {
    const attempts = records(1, ['98']);
    const policyExplanation = 'Forum score < 1 <b>review</b>';
    attempts[0]!.pushAttributes({ reasons: JSON.stringify({ reasons: ['policy'], context: { policyExplanation } }), sfsData });
    find.mockResolvedValueOnce(attempts);
    const out = await list();

    expect(out.first('.BlockedRegistrations-summaryReasons').textContent).toBe('Custom registration policy');
    out.click('.BlockedRegistrations-summary');
    expect(out.first('.BlockEvidence-policyExplanation').textContent).toBe(policyExplanation);
    expect(out).not.toHaveElement('.BlockEvidence-policyExplanation b');
    expect(out.first('.BlockEvidence').textContent.includes('lookup failed')).toBe(JSON.parse(sfsData).success === false);
  }
);

test('each entry has a summary that opens and closes it', async () => {
  const out = await list();
  const selector = '.BlockedRegistrations--item:first-child .BlockedRegistrations-summary';

  expect(out).toHaveElement(`${selector}[aria-expanded="false"]`);
  expect(out.first(`${selector} .BlockedRegistrations-summaryEmail`).textContent).toBe('spam1@example.com');
  expect(out).toHaveElement(`${selector} .BlockedRegistrations-summaryWhen`);
  expect(out.first(`${selector} .BlockedRegistrations-summaryReasons`).textContent).toBe('Blacklisted');
  expect(out).not.toHaveElement('.BlockedRegistrations--item--expanded');

  out.click(selector);
  expect(out).toHaveElement('.BlockedRegistrations--item--expanded');
  expect(out).toHaveElement(`${selector}[aria-expanded="true"][aria-controls="BlockedRegistration-1"]`);

  out.click(selector);
  expect(out).not.toHaveElement('.BlockedRegistrations--item--expanded');
});

test('deleting asks first, and does nothing when the admin backs out', async () => {
  const out = await list();
  const confirm = jest.spyOn(app, 'confirm').mockResolvedValue(false);
  const request = jest.spyOn(app, 'request');

  await out.instance().deleteEntry(out.instance().blockedRegistrations![0]);

  expect(confirm).toHaveBeenCalledWith(expect.objectContaining({ danger: true }));
  expect(request).not.toHaveBeenCalled();
  expect(out.instance().blockedRegistrations).toHaveLength(2);
  expect(out.instance().total).toBe(2);
});

const ids = (from: number, to: number) => Array.from({ length: to - from + 1 }, (_, i) => String(from + i));
const deferred = <T,>() => {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((r) => (resolve = r));
  return { promise, resolve };
};

test('the delete button removes its own entry once the server confirms, and counts it out of the total', async () => {
  const out = await list();
  jest.spyOn(app, 'confirm').mockResolvedValue(true);
  const request = deferred<void>();
  const del = jest.spyOn(out.instance().blockedRegistrations![0], 'delete').mockReturnValue(request.promise as any);

  out.click('.BlockedRegistrations--item:first-child .BlockedRegistrations-item--actions .Button');
  await flush();
  out.redraw();

  expect(del).toHaveBeenCalled();
  expect(out).toHaveElement('#BlockedRegistration-1');
  expect(out).toHaveElement('.BlockedRegistrations--item:first-child .BlockedRegistrations-item--actions .Button.loading');

  request.resolve();
  await flush();
  out.redraw();

  expect(out).not.toHaveElement('#BlockedRegistration-1');
  expect(out).toHaveElement('#BlockedRegistration-2');
  expect(out.first('.BlockedRegistrations-total').textContent).toBe('1 blocked registration');
  expect(out.instance().totalUnfiltered).toBe(1);
  expect(find).toHaveBeenCalledTimes(1);
});

test('an entry already deleted elsewhere is removed, without an error alert', async () => {
  const out = await list();
  const target = out.instance().blockedRegistrations![0];
  jest.spyOn(app, 'confirm').mockResolvedValue(true);
  const del = jest.spyOn(target, 'delete').mockRejectedValue(requestError(404));

  await out.instance().deleteEntry(target);
  out.redraw();

  const errorHandler = (del.mock.calls[0][1] as any).errorHandler;
  expect(errorHandler(requestError(404))).toBeUndefined();
  expect(errorHandler(requestError(500))).toBe(false);

  expect(out).not.toHaveElement('#BlockedRegistration-1');
  expect(out.first('.BlockedRegistrations-total').textContent).toBe('1 blocked registration');
  expect(app.store.getById('blocked-registrations', '1')).toBeUndefined();
});

test('a failed delete keeps the entry', async () => {
  const out = await list();
  jest.spyOn(app, 'confirm').mockResolvedValue(true);
  jest.spyOn(out.instance().blockedRegistrations![0], 'delete').mockRejectedValue(requestError(500));

  await out.instance().deleteEntry(out.instance().blockedRegistrations![0]);
  out.redraw();

  expect(out).toHaveElement('#BlockedRegistration-1');
  expect(out.first('.BlockedRegistrations-total').textContent).toBe('2 blocked registrations');
  expect(out).not.toHaveElement('.Button.loading');
});

test('deleting from a full page refetches it in the background, so the next entry moves up', async () => {
  find.mockResolvedValueOnce(records(21, ids(1, 20)) as any);
  const out = await list();
  jest.spyOn(app, 'confirm').mockResolvedValue(true);
  jest.spyOn(out.instance().blockedRegistrations![0], 'delete').mockResolvedValue(undefined as any);
  const refill = deferred<any>();
  find.mockReturnValueOnce(refill.promise);

  await out.instance().deleteEntry(out.instance().blockedRegistrations![0]);
  out.redraw();

  // The remaining entries stay on screen while the page reloads.
  expect(out).not.toHaveElement('.LoadingIndicator');
  expect(out.find('.BlockedRegistrations--item')).toHaveLength(19);
  expect(find).toHaveBeenLastCalledWith('blocked-registrations', expect.objectContaining({ page: { offset: 0, limit: 20 } }));

  refill.resolve(records(20, ids(2, 21)));
  await flush();
  out.redraw();

  expect(out.find('.BlockedRegistrations--item')).toHaveLength(20);
  expect(out).toHaveElement('#BlockedRegistration-21');
  expect(out.first('.BlockedRegistrations-total').textContent).toBe('20 blocked registrations');
});

test('a failed background refetch keeps the entries already shown', async () => {
  find.mockResolvedValueOnce(records(21, ids(1, 20)) as any);
  const out = await list();
  jest.spyOn(app, 'confirm').mockResolvedValue(true);
  jest.spyOn(console, 'error').mockImplementation(() => {});
  jest.spyOn(out.instance().blockedRegistrations![0], 'delete').mockResolvedValue(undefined as any);
  find.mockRejectedValueOnce(requestError(500));

  await out.instance().deleteEntry(out.instance().blockedRegistrations![0]);
  await flush();
  out.redraw();

  expect(out.find('.BlockedRegistrations--item')).toHaveLength(19);
  expect(out.first('.BlockedRegistrations-total').textContent).toBe('20 blocked registrations');
});

test('emptying a page that has more behind it loads the entries that remain', async () => {
  const out = await list();
  find.mockResolvedValueOnce(records(21, ['21']) as any);
  await out.instance().loadData(2);
  jest.spyOn(app, 'confirm').mockResolvedValue(true);
  jest.spyOn(out.instance().blockedRegistrations![0], 'delete').mockResolvedValue(undefined as any);
  find.mockResolvedValueOnce(records(20, ids(1, 20)) as any);

  await out.instance().deleteEntry(out.instance().blockedRegistrations![0]);
  await flush();
  out.redraw();

  expect(find).toHaveBeenLastCalledWith('blocked-registrations', expect.objectContaining({ page: { offset: 0, limit: 20 } }));
  expect(out.instance().currentPage).toBe(1);
  expect(out.find('.BlockedRegistrations--item')).toHaveLength(20);
});

test('moving to another page while a delete runs is not undone when the delete finishes', async () => {
  find.mockResolvedValueOnce(records(41, ids(1, 20)) as any);
  const out = await list();
  jest.spyOn(app, 'confirm').mockResolvedValue(true);
  const request = deferred<void>();
  jest.spyOn(out.instance().blockedRegistrations![0], 'delete').mockReturnValue(request.promise as any);
  const pageTwo = deferred<any>();
  find.mockReturnValueOnce(pageTwo.promise);

  const deleting = out.instance().deleteEntry(out.instance().blockedRegistrations![0]);
  await flush();
  out.instance().loadData(2);
  find.mockResolvedValueOnce(records(40, ids(22, 41)) as any);
  request.resolve();
  await deleting;
  pageTwo.resolve(records(41, ids(21, 40)));
  await flush();
  out.redraw();

  // The page-2 load that the delete overtook is dropped; the refetch the delete started is of page 2.
  expect(find).toHaveBeenLastCalledWith('blocked-registrations', expect.objectContaining({ page: { offset: 20, limit: 20 } }));
  expect(out.instance().currentPage).toBe(2);
  expect(out).toHaveElement('#BlockedRegistration-41');
  expect(out).not.toHaveElement('#BlockedRegistration-21');
  expect(out.first('.BlockedRegistrations-total').textContent).toBe('40 blocked registrations');
});

test('a load overtaken by a newer one is dropped', async () => {
  const out = await list();
  const older = deferred<any>();
  find.mockReturnValueOnce(older.promise).mockResolvedValueOnce(records(1, ['5']) as any);

  const first = out.instance().loadData(1);
  await out.instance().loadData(1);
  older.resolve(records(2, ['1', '2']));
  await first;
  out.redraw();

  expect(out.instance().blockedRegistrations!.map((b) => b.id())).toEqual(['5']);
});

test('an entry without an email is summarised by its username, then its IP', async () => {
  const out = await list();
  const [first] = out.instance().blockedRegistrations!;

  first.pushAttributes({ email: 'unknown' });
  expect(out.instance().identifier(first)).toBe('spam1');

  first.pushAttributes({ username: 'unknown' });
  expect(out.instance().identifier(first)).toBe('192.0.2.1');
});
