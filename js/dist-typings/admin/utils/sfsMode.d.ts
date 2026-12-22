export declare const SFS_MODE_SETTING = "fof-anti-spam.sfsMode";
export declare const SfsMode: {
    readonly Online: "online";
    readonly Offline: "offline";
    readonly Disabled: "disabled";
};
export type SfsMode = (typeof SfsMode)[keyof typeof SfsMode];
