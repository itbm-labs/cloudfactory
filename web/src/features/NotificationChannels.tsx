import { useState } from "react";
import { useAction, useLoad } from "../api/hooks";
import { addChannel, changeChannel, listChannels, removeChannel, testChannel } from "../api/notificationChannels";
import type { ChannelInput, ChannelScope, ChannelScopeOption, ChannelType, NotificationChannel, SavedChannel } from "../api/notificationChannels";
import type { NotificationEvent } from "../api/notifications";
import { Card, Field, FormError, Modal, RowMenu, Status, TableWrap } from "../components/ui";
import { relativeTime } from "../lib/format";
import { CopyField } from "../pages/website/AccessTab";

/** The types of channel, with where to get the address. One type on each line. */
const TYPES: Record<ChannelType, { label: string; help: string; placeholder: string }> = {
  discord: { label: "Discord", help: "In Discord, open the settings of the channel, then Integrations, then Webhooks. Make a webhook, then copy its URL.", placeholder: "https://discord.com/api/webhooks/…" },
  slack: { label: "Slack", help: "In Slack, make an app with incoming webhooks, or add the app \"Incoming WebHooks\". Select the channel, then copy the webhook URL.", placeholder: "https://hooks.slack.com/services/…" },
  teams: { label: "Microsoft Teams", help: "In Teams, open the channel and select Workflows. Use the template \"Send webhook alerts to a channel\", then copy the URL of the workflow.", placeholder: "https://…logic.azure.com/workflows/…" },
  telegram: { label: "Telegram", help: "Make a bot with @BotFather and copy its token. Add the bot to the group or the channel. Then give the chat ID, for example -1001234567890, or @name for a public channel.", placeholder: "" },
  webhook: { label: "Webhook", help: "The panel sends a signed POST request with JSON to your HTTPS address. After you add the channel, the panel shows the secret that checks the signature.", placeholder: "https://hooks.example.com/cloudfactory" },
};

const TYPE_ORDER: ChannelType[] = ["slack", "teams", "discord", "telegram", "webhook"];

const SCOPES: Record<ChannelScope, { label: string; hint: string }> = {
  personal: { label: "Only me", hint: "The events that you get." },
  account: { label: "Account", hint: "The events of the account. Each manager of the account can change the channel." },
  panel: { label: "Panel", hint: "The events of the administrators." },
};

/** The name of the type of a channel, for example in the list of sent notifications. */
export function channelLabel(type: ChannelType): string {
  return TYPES[type]?.label ?? type;
}

/**
 * The chat and webhook channels of the user. A channel gets the same events as the email. A
 * user without write access sees the channels with no actions.
 */
export function NotificationChannels() {
  const list = useLoad(listChannels, []);
  const [editing, setEditing] = useState<{ channel?: NotificationChannel } | null>(null);
  const [removing, setRemoving] = useState<NotificationChannel | null>(null);
  const [secret, setSecret] = useState<{ name: string; value: string } | null>(null);
  const [result, setResult] = useState<{ name: string; error: string | null } | null>(null);
  const [testing, setTesting] = useState<string | null>(null);
  const test = useAction(testChannel);
  const change = useAction(changeChannel);
  const remove = useAction(removeChannel);
  const channels = list.data?.data ?? [];
  const scopes = list.data?.scopes ?? [];
  // Each user, each account and the panel has a limit of channels. A full scope takes no new channel.
  const limit = list.data?.limit ?? Infinity;
  const open = scopes.filter((s) => channels.filter((c) => c.scope === s.scope).length < limit);
  const full = scopes.length > open.length;

  const sendTest = async (c: NotificationChannel) => {
    setResult(null);
    setTesting(c.name);
    const r = await test.run(c.id);
    setTesting(null);
    setResult({ name: c.name, error: r.ok ? null : r.error.message });
    list.reload();
  };
  const flip = async (c: NotificationChannel) => {
    const r = await change.run(c.id, { enabled: !c.enabled });
    if (r.ok && list.data) list.set({ ...list.data, data: channels.map((x) => (x.id === c.id ? r.value : x)) });
  };
  const saved = (s: SavedChannel) => {
    setEditing(null);
    if (s.secret) setSecret({ name: s.name, value: s.secret });
    list.reload();
  };

  return (
    <Card title="Chat and webhooks" actions={scopes.length > 0 && (
      <button type="button" className="btn btn-sm btn-primary" disabled={open.length === 0} onClick={() => setEditing({})}>Add channel</button>
    )}>
      <div className="card-body" style={{ paddingBottom: 8 }}>
        <p className="muted">The panel can also send the events to Slack, Microsoft Teams, Discord, Telegram or your own webhook. A channel gets its events also when you turn off the email.</p>
        {full && <p className="hint" style={{ marginTop: 6 }}>You can have {limit} channels for each user, each account and the panel.{open.length === 0 && " Remove a channel to add a new one."}</p>}
        <FormError error={list.error ?? change.error ?? remove.error} />
        {testing && <p role="status" style={{ marginTop: 10 }}>Sending a test message to {testing}…</p>}
        {result && (result.error
          ? <div className="alert alert-danger" role="alert" style={{ marginTop: 10 }}><p><strong>The test message to {result.name} failed.</strong> {result.error}</p></div>
          : <p role="status" style={{ marginTop: 10 }}><Status tone="success">Sent</Status> {result.name} accepted the test message.</p>)}
      </div>
      <TableWrap>
        <table>
          <thead><tr><th scope="col">Channel</th><th scope="col">Gets</th><th scope="col">Events</th><th scope="col">State</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
            {channels.map((c) => (
              <tr key={c.id}>
                <td><strong>{c.name}</strong><span className="cell-sub">{channelLabel(c.type)} · <span className="mono" style={{ overflowWrap: "anywhere" }}>{c.target}</span></span></td>
                <td>{SCOPES[c.scope].label}</td>
                <td className="nowrap">{c.events.length === 1 ? "1 event" : `${c.events.length} events`}</td>
                <td>
                  <Status tone={c.enabled ? "success" : "neutral"}>{c.enabled ? "On" : "Off"}</Status>
                  <span className="cell-sub">{c.lastSentAt ? `Last sent ${relativeTime(c.lastSentAt)}` : "Not sent yet"}</span>
                  {c.lastError && <span className="cell-sub text-warning" style={{ maxWidth: 320 }}>{c.lastError}</span>}
                </td>
                <td className="cell-actions" style={{ width: 60 }}>
                  {c.canEdit && (
                    <RowMenu label={`Actions for ${c.name}`} actions={[
                      { label: "Edit", onSelect: () => setEditing({ channel: c }) },
                      { label: "Send test message", disabled: test.busy, onSelect: () => void sendTest(c) },
                      { label: c.enabled ? "Turn off" : "Turn on", disabled: change.busy, onSelect: () => void flip(c) },
                      { label: "Remove", danger: true, onSelect: () => setRemoving(c) },
                    ]} />
                  )}
                </td>
              </tr>
            ))}
            {list.loading && !list.data && <tr><td colSpan={5} className="muted">Loading…</td></tr>}
            {!list.loading && list.data && channels.length === 0 && <tr><td colSpan={5} className="muted">No channels.</td></tr>}
          </tbody>
        </table>
      </TableWrap>
      {editing && <ChannelDialog channel={editing.channel} scopes={scopes} open={open} onClose={() => setEditing(null)} onSaved={saved} />}
      {removing && (
        <Modal title="Remove the channel?" onClose={() => setRemoving(null)} footer={<>
          <button type="button" className="btn" onClick={() => setRemoving(null)}>Cancel</button>
          <button type="button" className="btn btn-danger-solid" disabled={remove.busy} onClick={async () => {
            const r = await remove.run(removing.id);
            setRemoving(null);
            if (r.ok) list.reload();
          }}>Remove channel</button>
        </>}>
          <p>The panel stops the messages to <strong>{removing.name}</strong>, and removes the records of its messages.</p>
        </Modal>
      )}
      {secret && (
        <Modal title="Copy the signing secret" onClose={() => setSecret(null)} footer={<button type="button" className="btn btn-primary" onClick={() => setSecret(null)}>I copied the secret</button>}>
          <p>The panel shows the secret of <strong>{secret.name}</strong> one time only. Keep it in a secret store.</p>
          <p className="muted" style={{ margin: "8px 0 12px" }}>Your webhook uses the secret to check the header Cloudfactory-Signature of each request.</p>
          <CopyField value={secret.value} label="Signing secret" />
        </Modal>
      )}
    </Card>
  );
}

/**
 * Adds a channel, or changes one. The saved address and token stay when the fields are empty.
 * "scopes" has the events of each scope, and "open" the scopes that can take a new channel.
 */
function ChannelDialog({ channel, scopes, open, onClose, onSaved }: {
  channel?: NotificationChannel;
  scopes: ChannelScopeOption[];
  open: ChannelScopeOption[];
  onClose: () => void;
  onSaved: (c: SavedChannel) => void;
}) {
  const [type, setType] = useState<ChannelType>(channel?.type ?? "slack");
  const [scope, setScope] = useState<ChannelScope>(channel?.scope ?? open[0]?.scope ?? "personal");
  const options = scopes.find((s) => s.scope === scope)?.events ?? [];
  const [name, setName] = useState(channel?.name ?? "");
  const [url, setUrl] = useState("");
  const [botToken, setBotToken] = useState("");
  const [chatId, setChatId] = useState("");
  const [events, setEvents] = useState<NotificationEvent[]>(channel?.events ?? options.map((o) => o.event));
  const [newSecret, setNewSecret] = useState(false);
  const add = useAction(addChannel);
  const change = useAction(changeChannel);
  const action = channel ? change : add;
  const errors = action.error?.fields ?? {};
  // The errors of the events show under the list of the events.
  const eventErrors = Object.entries(errors).filter(([k]) => k.startsWith("events."));
  const all = options.length > 0 && options.every((o) => events.includes(o.event));
  const pick = (event: NotificationEvent, on: boolean) => setEvents(on ? [...events, event] : events.filter((e) => e !== event));
  const selectScope = (next: ChannelScope) => {
    const allowed = scopes.find((s) => s.scope === next)?.events.map((o) => o.event) ?? [];
    setScope(next);
    setEvents(events.filter((e) => allowed.includes(e)));
  };
  const submit = async () => {
    // The events in the order of the list.
    const chosen = options.map((o) => o.event).filter((e) => events.includes(e));
    const target: ChannelInput = type === "telegram"
      ? { ...(botToken.trim() || !channel ? { botToken: botToken.trim() } : {}), ...(chatId.trim() || !channel ? { chatId: chatId.trim() } : {}) }
      : url.trim() || !channel ? { url: url.trim() } : {};
    const r = channel
      ? await change.run(channel.id, { name, events: chosen, ...target, ...(newSecret ? { newSecret: true } : {}) })
      : await add.run({ scope, type, name, events: chosen, ...target });
    if (r.ok) onSaved(r.value);
  };
  const info = TYPES[type];
  return (
    <Modal wide title={channel ? `Edit ${channel.name}` : "Add a channel"} onClose={onClose} footer={<>
      <button type="button" className="btn" onClick={onClose}>Cancel</button>
      <button type="submit" form="notification-channel" className="btn btn-primary" disabled={action.busy}>{action.busy ? "Saving…" : channel ? "Save" : "Add channel"}</button>
    </>}>
      <form id="notification-channel" noValidate onSubmit={(e) => { e.preventDefault(); void submit(); }}>
        <FormError error={action.error} shown={["name", "url", "botToken", "chatId", "events", "newSecret", ...eventErrors.map(([k]) => k)]} />
        {channel ? (
          <p style={{ marginBottom: 12 }}><strong>{info.label}</strong> · {SCOPES[channel.scope].label} · <span className="mono">{channel.target}</span></p>
        ) : (
          <fieldset className="radio-cards radio-cards-compact" style={{ marginBottom: 8 }}>
            <legend>Type</legend>
            {TYPE_ORDER.map((t) => (
              <label key={t} className="radio-card">
                <input type="radio" name="channel-type" checked={type === t} onChange={() => setType(t)} />
                <strong>{TYPES[t].label}</strong>
              </label>
            ))}
          </fieldset>
        )}
        <p className="hint" style={{ marginBottom: 12 }}>{info.help}</p>
        <div className="form-grid">
          <Field label="Name" hint="For example the name of the chat channel." error={errors.name}>{(p) => <input {...p} className="input" maxLength={100} value={name} onChange={(e) => setName(e.target.value)} />}</Field>
          {!channel && open.length > 1 && (
            <Field label="Who gets it" hint={SCOPES[scope].hint}>{(p) => (
              <select {...p} className="select" value={scope} onChange={(e) => selectScope(e.target.value as ChannelScope)}>
                {open.map((s) => <option key={s.scope} value={s.scope}>{SCOPES[s.scope].label}</option>)}
              </select>
            )}</Field>
          )}
          {type === "telegram" ? <>
            <Field label="Bot token" hint={channel ? "The panel keeps the saved token. Type a new one to change it." : "The panel keeps the token encrypted, and does not show it again."} error={errors.botToken}>{(p) => (
              <input {...p} className="input mono" type="password" autoComplete="off" value={botToken} onChange={(e) => setBotToken(e.target.value)} placeholder={channel ? "••••••••••" : "123456789:AAH…"} />
            )}</Field>
            <Field label="Chat ID" hint={channel ? "Leave it empty to keep the saved chat." : "For example -1001234567890, or @name."} error={errors.chatId}>{(p) => (
              <input {...p} className="input mono" autoComplete="off" value={chatId} onChange={(e) => setChatId(e.target.value)} placeholder={channel ? channel.target.replace(/^chat /, "") : "-1001234567890"} />
            )}</Field>
          </> : (
            <Field label="Webhook URL" hint={channel ? "The panel keeps the saved URL. Type a new one to change it." : "The panel keeps the URL encrypted, and does not show it again."} error={errors.url}>{(p) => (
              <input {...p} className="input mono" type="url" autoComplete="off" value={url} onChange={(e) => setUrl(e.target.value)} placeholder={channel ? "••••••••••" : info.placeholder} />
            )}</Field>
          )}
        </div>
        {channel?.type === "webhook" && (
          <label className="check" style={{ marginTop: 8 }}>
            <input type="checkbox" checked={newSecret} onChange={(e) => setNewSecret(e.target.checked)} />
            Make a new signing secret. The old secret stops at once.
          </label>
        )}
        <fieldset className="form-section" style={{ marginTop: 14 }}>
          <legend>Events</legend>
          <label className="check">
            <input type="checkbox" checked={all} onChange={(e) => setEvents(e.target.checked ? options.map((o) => o.event) : [])} />
            <strong>Select all</strong>
          </label>
          <div className="checkbox-list checkbox-list-wide">
            {options.map((o) => (
              <label key={o.event} className="check" style={{ alignItems: "flex-start", paddingTop: 6 }}>
                <input type="checkbox" checked={events.includes(o.event)} onChange={(e) => pick(o.event, e.target.checked)} />
                <span><strong>{o.label}</strong><span className="cell-sub">{o.description}</span></span>
              </label>
            ))}
          </div>
          {errors.events && <p className="error text-danger">{errors.events}</p>}
          {eventErrors.map(([k, v]) => <p key={k} className="error text-danger">{v}</p>)}
        </fieldset>
      </form>
    </Modal>
  );
}
