export const SFS_MODE_SETTING = 'fof-anti-spam.sfsMode';

export const SfsMode = {
  Online: 'online',
  Offline: 'offline',
  Disabled: 'disabled',
} as const;

export type SfsMode = (typeof SfsMode)[keyof typeof SfsMode];
