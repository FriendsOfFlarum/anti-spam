import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Form from 'flarum/common/components/Form';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import IPAddress from 'flarum/common/components/IPAddress';
import Pagination from 'flarum/common/components/Pagination';
import fullTime from 'flarum/common/helpers/fullTime';
import humanTime from 'flarum/common/helpers/humanTime';
import Icon from 'flarum/common/components/Icon';
import classList from 'flarum/common/utils/classList';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import BlockedRegistration from '../../common/models/BlockedRegistration';
import BlockedRegistrationSearch from './BlockedRegistrationSearch';
import BlockEvidenceSummary from './BlockEvidenceSummary';
import parseBlockedRegistrationQuery from '../utils/parseBlockedRegistrationQuery';
import blockEvidence from '../utils/blockEvidence';
import RequestError from 'flarum/common/utils/RequestError';

export interface IBlockedRegistrationListAttrs extends ComponentAttrs {}

export default class BlockedRegistrationList extends Component<IBlockedRegistrationListAttrs> {
  static readonly ITEMS_PER_PAGE: number = 20;

  blockedLoading: boolean = false;
  blockedRegistrations: BlockedRegistration[] | null | undefined = null;

  currentPage: number = 1;
  /** Total matching records, from the API's page meta — not a page count. */
  total: number = 0;

  /** The raw `key:value` search query, parsed into filters when the request is made. */
  query: string = '';

  /** Total with no filters applied, to tell "nothing recorded" from "nothing matched". */
  totalUnfiltered: number = 0;

  expanded: Set<string> = new Set();

  deleting: Set<string> = new Set();

  /** The page most recently asked for, which `currentPage` only becomes once it has loaded. */
  requestedPage: number = 1;

  /** Bumped per load, so a response that a newer load has overtaken is dropped. */
  loadSeq: number = 0;

  oninit(vnode: Mithril.Vnode<IBlockedRegistrationListAttrs, this>) {
    super.oninit(vnode);

    this.loadData();
  }

  view(): Mithril.Children {
    return (
      <div className="FoFAntiSpamSettings FoFAntiSpamSettings--blockedRegistrations">
        <Form>
          <h3>{app.translator.trans('fof-anti-spam.admin.blocked_registrations.title')}</h3>
          <p className="helpText">{app.translator.trans('fof-anti-spam.admin.blocked_registrations.help')}</p>

          {/* Kept while a filter matches nothing, so it can be undone. */}
          {(this.hasRecords() || this.hasActiveFilters()) && (
            <BlockedRegistrationSearch
              query={this.query}
              loading={this.blockedLoading}
              onsubmit={(query: string) => {
                this.query = query;
                this.loadData(1);
              }}
            />
          )}

          {this.blockedLoading && <LoadingIndicator />}

          {!this.blockedLoading && this.blockedRegistrations && this.blockedRegistrations.length === 0 && (
            <div>
              <p>
                {this.hasActiveFilters()
                  ? app.translator.trans('fof-anti-spam.admin.blocked_registrations.filters.no-matches')
                  : app.translator.trans('fof-anti-spam.admin.blocked_registrations.no-records')}
              </p>
            </div>
          )}
          {!this.blockedLoading && this.blockedRegistrations && this.blockedRegistrations.length > 0 && (
            <div>
              <div className="BlockedRegistrations--list">
                {this.blockedRegistrations.map((blockedRegistration) => {
                  const expanded = this.expanded.has(blockedRegistration.id()!);

                  return (
                    <div
                      key={blockedRegistration.id()}
                      className={classList('BlockedRegistrations--item', { 'BlockedRegistrations--item--expanded': expanded })}
                    >
                      {this.summary(blockedRegistration, expanded)}
                      <div className="BlockedRegistrations-item--details" id={this.detailsId(blockedRegistration)}>
                        {this.detailItems(blockedRegistration).toArray()}
                      </div>
                      <div className="BlockedRegistrations-item--actions">{this.actionItems(blockedRegistration).toArray()}</div>
                    </div>
                  );
                })}
              </div>
              <p className="BlockedRegistrations-total">
                {app.translator.trans('fof-anti-spam.admin.blocked_registrations.total', { count: this.total })}
              </p>
              {this.renderPagination()}
            </div>
          )}
        </Form>
      </div>
    );
  }

  /**
   * @param background Keep the current entries on screen while loading, and if loading fails.
   */
  async loadData(page: number = 1, background: boolean = false) {
    const seq = ++this.loadSeq;

    this.requestedPage = page;

    if (!background) {
      this.blockedLoading = true;
      m.redraw();
    }

    try {
      const response = await app.store.find<BlockedRegistration[]>('blocked-registrations', {
        filter: parseBlockedRegistrationQuery(this.query),
        page: {
          offset: (page - 1) * BlockedRegistrationList.ITEMS_PER_PAGE,
          limit: BlockedRegistrationList.ITEMS_PER_PAGE,
        },
      });

      if (seq !== this.loadSeq) return;

      this.blockedRegistrations = response;

      const total = response.payload?.meta?.page?.total;

      this.total = typeof total === 'number' ? total : response.length;

      if (!this.hasActiveFilters()) {
        this.totalUnfiltered = this.total;
      }
    } catch (error) {
      if (seq !== this.loadSeq) return;

      console.error(error);

      if (!background) {
        this.blockedRegistrations = [];
        this.total = 0;
      }
    }

    this.blockedLoading = false;
    this.currentPage = page;
    m.redraw();
  }

  /**
   * Whether the table holds anything at all, as opposed to the current query matching nothing.
   * Taken from unfiltered loads, so a query that matches nothing cannot make the page claim the
   * forum has never blocked a registration.
   */
  hasRecords(): boolean {
    return this.totalUnfiltered > 0;
  }

  hasActiveFilters(): boolean {
    return this.query !== '';
  }

  renderPagination(): Mithril.Children {
    if (this.total <= BlockedRegistrationList.ITEMS_PER_PAGE) return null;

    return (
      <Pagination
        currentPage={this.currentPage}
        loadingPageNumber={this.blockedLoading ? this.currentPage : undefined}
        total={this.total}
        perPage={BlockedRegistrationList.ITEMS_PER_PAGE}
        onChange={(page: number) => this.loadData(page)}
      />
    );
  }

  detailsId(blockedRegistration: BlockedRegistration): string {
    return `BlockedRegistration-${blockedRegistration.id()}`;
  }

  /** Hidden by the stylesheet on wider screens. */
  summary(blockedRegistration: BlockedRegistration, expanded: boolean): Mithril.Children {
    const id = blockedRegistration.id()!;
    const attemptedAt = blockedRegistration.attemptedAt();
    const reasons = blockEvidence(blockedRegistration).reasons ?? [];

    return (
      <button
        type="button"
        className="BlockedRegistrations-summary"
        aria-expanded={expanded ? 'true' : 'false'}
        aria-controls={this.detailsId(blockedRegistration)}
        onclick={() => {
          if (expanded) this.expanded.delete(id);
          else this.expanded.add(id);
        }}
      >
        <span className="BlockedRegistrations-summaryText">
          <span className="BlockedRegistrations-summaryEmail">{this.identifier(blockedRegistration)}</span>
          <span className="BlockedRegistrations-summaryWhen">{attemptedAt ? humanTime(attemptedAt) : <em>&mdash;</em>}</span>
          {reasons.length > 0 && (
            <span className="BlockedRegistrations-summaryReasons">
              {reasons.map((reason) => (
                <span className="BlockEvidence-reason">
                  {app.translator.trans(`fof-anti-spam.admin.blocked_registrations.evidence.rule.${reason}`)}
                </span>
              ))}
            </span>
          )}
        </span>
        <Icon name={expanded ? 'fas fa-chevron-up' : 'fas fa-chevron-down'} className="BlockedRegistrations-summaryIcon" />
      </button>
    );
  }

  identifier(blockedRegistration: BlockedRegistration): string {
    // How the backend stores a field the attempt did not send (BlockedRegistration::MISSING).
    const missing = 'unknown';

    return (
      [blockedRegistration.email(), blockedRegistration.username(), blockedRegistration.ip()].find((value) => value && value !== missing) ?? missing
    );
  }

  async deleteEntry(blockedRegistration: BlockedRegistration) {
    const confirmed = await app.confirm({
      message: app.translator.trans('fof-anti-spam.admin.blocked_registrations.delete_confirmation'),
      confirmText: app.translator.trans('fof-anti-spam.admin.blocked_registrations.delete_entry'),
      danger: true,
    });

    if (!confirmed) return;

    const id = blockedRegistration.id()!;
    const seqAtStart = this.loadSeq;

    this.deleting.add(id);
    m.redraw();

    try {
      // Someone else deleting it first is no error to this admin, so 404 gets no alert.
      await blockedRegistration.delete({}, { errorHandler: (error: RequestError) => (error.status === 404 ? undefined : false) });
    } catch (error) {
      if (!(error instanceof RequestError && error.status === 404)) {
        this.deleting.delete(id);
        m.redraw();

        if (!(error instanceof RequestError)) throw error;

        return;
      }

      blockedRegistration.exists = false;
      app.store.remove(blockedRegistration);
    }

    this.deleting.delete(id);
    this.expanded.delete(id);

    // A list reloaded while the request ran no longer holds the entry, and has the server's counts.
    if (this.blockedRegistrations?.some((b) => b.id() === id)) {
      this.blockedRegistrations = this.blockedRegistrations.filter((b) => b.id() !== id);
      this.total = Math.max(0, this.total - 1);
      this.totalUnfiltered = Math.max(0, this.totalUnfiltered - 1);
    }

    const remaining = this.blockedRegistrations?.length ?? 0;
    const shown = (this.currentPage - 1) * BlockedRegistrationList.ITEMS_PER_PAGE + remaining;
    // Later entries move up a place, and a load started meanwhile may have read the table before the delete.
    const stale = this.total > shown || (remaining === 0 && this.total > 0) || this.loadSeq !== seqAtStart;

    if (stale) {
      const lastPage = Math.max(1, Math.ceil(this.total / BlockedRegistrationList.ITEMS_PER_PAGE));

      // In the background, so the entries the admin is scrolled among stay put.
      this.loadData(Math.min(this.requestedPage, lastPage), remaining > 0);
    }

    m.redraw();
  }

  detailItems(blockedRegistration: BlockedRegistration): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    const attemptedAt = blockedRegistration.attemptedAt();

    items.add(
      'attemptedAt',
      <div className="BlockedRegistrations-item--details">
        <span className="BlockedRegistrations-label">{app.translator.trans('fof-anti-spam.admin.blocked_registrations.attempted-at')}</span>
        {/* No fallback to now: a missing date would pass for a block seconds ago. */}
        <span className="BlockedRegistrations-value">{attemptedAt ? fullTime(attemptedAt) : <em>&mdash;</em>}</span>
      </div>,
      100
    );

    items.add(
      'ip',
      <div className="BlockedRegistrations-item--details">
        <span className="BlockedRegistrations-label">{app.translator.trans('fof-anti-spam.admin.blocked_registrations.ip')}</span>
        <span className="BlockedRegistrations-value">
          <IPAddress ip={blockedRegistration.ip()} />
        </span>
      </div>,
      90
    );

    items.add(
      'email',
      <div className="BlockedRegistrations-item--details">
        <span className="BlockedRegistrations-label">{app.translator.trans('fof-anti-spam.admin.blocked_registrations.email')}</span>
        <span className="BlockedRegistrations-value">{blockedRegistration.email()}</span>
      </div>,
      80
    );

    items.add(
      'username',
      <div className="BlockedRegistrations-item--details">
        <span className="BlockedRegistrations-label">{app.translator.trans('fof-anti-spam.admin.blocked_registrations.username')}</span>
        <span className="BlockedRegistrations-value">{blockedRegistration.username()}</span>
      </div>,
      70
    );

    if (blockedRegistration.provider()) {
      items.add(
        'provider',
        <div className="BlockedRegistrations-item--details">
          <span className="BlockedRegistrations-label">{app.translator.trans('fof-anti-spam.admin.blocked_registrations.login-provider')}</span>
          <span className="BlockedRegistrations-value">
            <code>{blockedRegistration.provider()}</code>
          </span>
        </div>,
        60
      );
    }

    items.add(
      'evidence',
      <div className="BlockedRegistrations-item--details">
        <span className="BlockedRegistrations-label">{app.translator.trans('fof-anti-spam.admin.blocked_registrations.evidence.label')}</span>
        <span className="BlockedRegistrations-value">
          <BlockEvidenceSummary registration={blockedRegistration} />
        </span>
      </div>,
      20
    );

    items.add(
      'rawData',
      <div className="BlockedRegistrations-item--details">
        <span className="BlockedRegistrations-label" />
        <span className="BlockedRegistrations-value">
          {/* Loaded on demand, from the jsDirectory registered in extend.php. */}
          <Button
            className="Button Button--text"
            icon="fas fa-code"
            onclick={() => app.modal.show(() => import('./RawDataModal'), { registration: blockedRegistration })}
          >
            {app.translator.trans('fof-anti-spam.admin.blocked_registrations.raw_data.button')}
          </Button>
        </span>
      </div>,
      10
    );

    return items;
  }

  actionItems(blockedRegistration: BlockedRegistration): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'delete',
      <Button
        className="Button Button--danger"
        icon="fas fa-trash"
        loading={this.deleting.has(blockedRegistration.id()!)}
        onclick={() => this.deleteEntry(blockedRegistration)}
      >
        {app.translator.trans('fof-anti-spam.admin.blocked_registrations.delete_entry')}
      </Button>
    );

    return items;
  }
}
