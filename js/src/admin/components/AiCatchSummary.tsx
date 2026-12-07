import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';

interface AiLast30Days {
  judged: number;
  caught: number;
  confirmed: number;
  overturned: number;
  missed: number;
}

export default class AiCatchSummary extends Component {
  figures: AiLast30Days | null = null;
  failed = false;

  oninit(vnode: any) {
    super.oninit(vnode);

    app
      .request<{ aiLast30Days?: AiLast30Days }>({
        method: 'GET',
        url: `${app.forum.attribute('apiUrl')}/fof/anti-spam/statistics`,
        params: { period: 'ai' },
      })
      .then((stats) => {
        if (stats.aiLast30Days) this.figures = stats.aiLast30Days;
        else this.failed = true;
      })
      .catch(() => (this.failed = true))
      .finally(() => m.redraw());
  }

  view() {
    if (this.failed) {
      return <p className="helpText">{app.translator.trans('fof-anti-spam.admin.statistics.failed')}</p>;
    }

    if (!this.figures) return <LoadingIndicator display="inline" />;

    return (
      <p className="AiCatchSummary helpText">{app.translator.trans('fof-anti-spam.admin.settings.content-filter.ai_summary', { ...this.figures })}</p>
    );
  }
}
