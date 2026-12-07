import Component from 'flarum/common/Component';
interface AiLast30Days {
    judged: number;
    caught: number;
    confirmed: number;
    overturned: number;
    missed: number;
}
export default class AiCatchSummary extends Component {
    figures: AiLast30Days | null;
    failed: boolean;
    oninit(vnode: any): void;
    view(): JSX.Element;
}
export {};
