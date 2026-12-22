// Chat and webhook channels of notifications (docs/notification-channels.md) for each user, each
// account and the panel. The card loads this data when it opens, so it is not in the state of
// the store.

import * as live from "./live";
import type { NotificationEvent } from "./notifications";
import { ApiError } from "./store";

export type ChannelType = "slack" | "teams" | "discord" | "telegram" | "webhook";

/** "personal": the user only. "account": the account of an owner or a reseller. "panel": the administrators. */
export type ChannelScope = "personal" | "account" | "panel";

export interface NotificationChannel {
  id: string;
  scope: ChannelScope;
  type: ChannelType;
  name: string;
  events: NotificationEvent[];
  enabled: boolean;
  /** A hint of the target, for example "hooks.slack.com/…/a1B2". Never the token or the full address. */
  target: string;
  lastError: string | null;
  lastSentAt: string | null;
  createdAt: string;
  canEdit: boolean;
}

export interface ChannelEvent {
  event: NotificationEvent;
  label: string;
  description: string;
}

/** A scope in which the user can add a channel, with the events that a channel of the scope can get. */
export interface ChannelScopeOption {
  scope: ChannelScope;
  events: ChannelEvent[];
}

export interface ChannelList {
  data: NotificationChannel[];
  scopes: ChannelScopeOption[];
  /** The largest number of channels of one user, one account or the panel. */
  limit: number;
}

/** The channel of a sent notification. Null for an email. */
export interface DeliveryChannel {
  id: string;
  type: ChannelType;
  name: string;
}

export interface ChannelInput {
  name?: string;
  events?: NotificationEvent[];
  enabled?: boolean;
  /** A type with an address (all types except Telegram). Undefined keeps the saved address. */
  url?: string;
  /** Telegram. Undefined keeps the saved token. */
  botToken?: string;
  chatId?: string;
  /** Webhook: make a new signing secret. */
  newSecret?: boolean;
}

export interface NewChannelInput extends ChannelInput {
  scope: ChannelScope;
  type: ChannelType;
  name: string;
  events: NotificationEvent[];
}

/** A channel after a change. A webhook has its signing secret one time only. */
export type SavedChannel = NotificationChannel & { secret?: string };

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const path = (id: string) => `/notification-channels/${encodeURIComponent(id)}`;

export const listChannels = () => call(() => live.request<ChannelList>("GET", "/notification-channels"));

export const addChannel = (input: NewChannelInput) => call(() => live.request<SavedChannel>("POST", "/notification-channels", input));

export const changeChannel = (id: string, input: ChannelInput) => call(() => live.request<SavedChannel>("PATCH", path(id), input));

export const removeChannel = (id: string) => call(() => live.request<void>("DELETE", path(id)));

/** Sends a test message now. A channel that does not accept it gives an error with the reason. */
export async function testChannel(id: string): Promise<{ ok: true }> {
  try {
    return await live.request<{ ok: true }>("POST", `${path(id)}/test`);
  } catch (e) {
    // The answer of a failed test is { ok: false, message }: the message is the reason.
    if (e instanceof live.LiveError) throw new ApiError((e.body as { message?: string } | undefined)?.message || e.message, e.fields, e.status);
    throw e;
  }
}
