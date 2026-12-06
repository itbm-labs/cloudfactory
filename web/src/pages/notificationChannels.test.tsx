import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { ChannelList } from "../api/notificationChannels";
import type { NotificationDelivery } from "../api/notifications";
import { getState } from "../api/store";
import type { Role } from "../api/types";
import { reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, before?: (api: PanelApi) => void): Promise<PanelApi> {
  const api = await signedIn(role);
  before?.(api);
  render(<MemoryRouter initialEntries={["/settings/notifications"]}><App /></MemoryRouter>);
  return api;
}

const card = async () => (await screen.findByRole("heading", { name: "Chat and webhooks" })).closest(".card") as HTMLElement;

const saved = (over: Record<string, unknown>) => ({
  id: "01m7cqzs80k09pgk0000000099", scope: "personal", type: "slack", name: "New", events: ["job.failed"], enabled: true,
  target: "hooks.slack.com/…/abcd", lastError: null, lastSentAt: null, createdAt: "2026-11-29T10:00:00+00:00", canEdit: true, ...over,
});

describe("the chat and webhook channels", () => {
  it("lists the channels of the user and of the account", async () => {
    await open("owner");
    const channels = await card();
    const slack = (await within(channels).findByText("#acme-alerts")).closest("tr")!;
    expect(slack.textContent).toContain("Slack");
    expect(slack.textContent).toContain("hooks.slack.com/…/3Zt1");
    expect(slack.textContent).toContain("Only me");
    expect(slack.textContent).toContain("6 events");
    expect(within(slack).getByText("On")).toBeTruthy();
    const telegram = within(channels).getByText("Acme on-call").closest("tr")!;
    expect(telegram.textContent).toContain("Account");
    expect(telegram.textContent).toContain("chat -100223…66");
  });

  it("shows the last error of a panel channel to an administrator", async () => {
    await open("administrator");
    const channels = await card();
    const discord = (await within(channels).findByText("Operations")).closest("tr")!;
    expect(discord.textContent).toContain("Panel");
    expect(discord.textContent).toContain("Discord answered with HTTP status 404.");
    const webhook = within(channels).getByText("Incident tool").closest("tr")!;
    expect(within(webhook).getByText("Off")).toBeTruthy();
    expect(webhook.textContent).toContain("Not sent yet");
  });

  it("adds a Slack channel with the selected events", async () => {
    const api = await open("owner");
    api.on("POST /notification-channels", (body) => [201, saved(body as Record<string, unknown>)]);
    fireEvent.click(within(await card()).getByRole("button", { name: "Add channel" }));
    const dialog = screen.getByRole("dialog");
    // Slack is the first type. The help names where to get the URL.
    expect((within(dialog).getByRole("radio", { name: "Slack" }) as HTMLInputElement).checked).toBe(true);
    expect(dialog.textContent).toContain("copy the webhook URL");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "#ops" } });
    fireEvent.change(within(dialog).getByLabelText("Webhook URL"), { target: { value: " https://hooks.slack.com/services/T0/B0/x " } });
    // All the events are selected first. Clear them, then select two.
    const all = within(dialog).getByRole("checkbox", { name: "Select all" }) as HTMLInputElement;
    expect(all.checked).toBe(true);
    fireEvent.click(all);
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Websites that are down/ }));
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Failed jobs/ }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Add channel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    // The events go in the order of the list.
    expect(api.changes.at(-1)).toEqual({
      method: "POST", path: "/notification-channels",
      body: { scope: "personal", type: "slack", name: "#ops", events: ["job.failed", "uptime.down"], url: "https://hooks.slack.com/services/T0/B0/x" },
    });
  });

  it("shows the signing secret of a new webhook one time", async () => {
    const api = await open("administrator");
    api.on("POST /notification-channels", (body) => [201, { ...saved({ ...(body as object), scope: "panel", type: "webhook" }), secret: "s3cr3t-value" }]);
    fireEvent.click(within(await card()).getByRole("button", { name: "Add channel" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("radio", { name: "Webhook" }));
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Pager" } });
    fireEvent.change(within(dialog).getByLabelText("Who gets it"), { target: { value: "panel" } });
    fireEvent.change(within(dialog).getByLabelText("Webhook URL"), { target: { value: "https://hooks.example.net/in" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add channel" }));
    const secret = await screen.findByRole("dialog", { name: "Copy the signing secret" });
    expect(within(secret).getByLabelText("Signing secret").textContent).toBe("s3cr3t-value");
    expect(secret.textContent).toContain("one time only");
    expect(api.changes.at(-1)?.body).toMatchObject({ scope: "panel", type: "webhook", name: "Pager", url: "https://hooks.example.net/in" });
    fireEvent.click(within(secret).getByRole("button", { name: "I copied the secret" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("sends a test message and shows the reason of a failure", async () => {
    const api = await open("administrator");
    const channels = await card();
    api.on("POST /notification-channels/*/test", () => ({ ok: true }));
    fireEvent.click(await within(channels).findByRole("button", { name: "Actions for Operations" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Send test message" }));
    expect(await within(channels).findByText(/Operations accepted the test message\./)).toBeTruthy();
    expect(api.changes.at(-1)).toEqual({ method: "POST", path: "/notification-channels/01m7cqzs80k09pgk0000000004/test", body: undefined });

    api.on("POST /notification-channels/*/test", () => [422, { ok: false, message: "Discord answered with HTTP status 404. The answer is \"Unknown Webhook\"." }]);
    fireEvent.click(within(channels).getByRole("button", { name: "Actions for Operations" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Send test message" }));
    const alert = await within(channels).findByRole("alert");
    expect(alert.textContent).toContain("The test message to Operations failed.");
    expect(alert.textContent).toContain("Unknown Webhook");
  });

  it("turns off a channel and removes one after a confirmation", async () => {
    const api = await open("owner");
    const channels = await card();
    api.on("PATCH /notification-channels/*", (body) => saved({ name: "#acme-alerts", ...(body as object) }));
    fireEvent.click(await within(channels).findByRole("button", { name: "Actions for #acme-alerts" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Turn off" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: "/notification-channels/01m7cqzs80k09pgk0000000001", body: { enabled: false } }));
    expect(await within(within(channels).getByText("#acme-alerts").closest("tr")!).findByText("Off")).toBeTruthy();

    api.on("DELETE /notification-channels/*", () => [204, null]);
    fireEvent.click(within(channels).getByRole("button", { name: "Actions for Acme on-call" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    const dialog = screen.getByRole("dialog", { name: "Remove the channel?" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove channel" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "DELETE", path: "/notification-channels/01m7cqzs80k09pgk0000000002", body: undefined }));
  });

  it("keeps the saved token of a Telegram channel when the field is empty", async () => {
    const api = await open("owner");
    api.on("PATCH /notification-channels/*", (body) => saved({ type: "telegram", ...(body as object) }));
    fireEvent.click(await within(await card()).findByRole("button", { name: "Actions for Acme on-call" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).queryByRole("radio")).toBeNull();
    fireEvent.change(within(dialog).getByLabelText("Chat ID"), { target: { value: "@acme_alerts" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({
      method: "PATCH", path: "/notification-channels/01m7cqzs80k09pgk0000000002",
      body: { name: "Acme on-call", events: ["uptime.down", "uptime.up", "malware.found"], chatId: "@acme_alerts" },
    });
  });

  it("shows the channels with no actions to a user who cannot change them", async () => {
    await open("owner", (api) => api.change<ChannelList>("/notification-channels", (list) => {
      list.scopes = [];
      for (const c of list.data) c.canEdit = false;
    }));
    const channels = await card();
    expect(await within(channels).findByText("#acme-alerts")).toBeTruthy();
    expect(within(channels).queryByRole("button", { name: "Add channel" })).toBeNull();
    expect(within(channels).queryByRole("button", { name: /^Actions for/ })).toBeNull();
  });

  it("shows only the personal channels to a member with a list of websites", async () => {
    // The API gives such a member its personal channels only.
    await open("owner", (api) => {
      getState().session.user.limitedWebsites = true;
      api.change<ChannelList>("/notification-channels", (list) => {
        list.data = list.data.filter((c) => c.scope === "personal");
        list.scopes = list.scopes.filter((s) => s.scope === "personal");
      });
    });
    const channels = await card();
    expect(await within(channels).findByText("#acme-alerts")).toBeTruthy();
    expect(within(channels).queryByText("Acme on-call")).toBeNull();
    fireEvent.click(within(channels).getByRole("button", { name: "Add channel" }));
    expect(within(screen.getByRole("dialog")).queryByLabelText("Who gets it")).toBeNull();
    expect(screen.queryByRole("heading", { name: "Notifications to your account" })).toBeNull();
  });

  it("does not offer a scope that has the largest number of channels", async () => {
    await open("owner", (api) => api.change<ChannelList>("/notification-channels", (list) => {
      list.limit = 1;
    }));
    const channels = await card();
    await within(channels).findByText("#acme-alerts");
    expect(channels.textContent).toContain("You can have 1 channels for each user, each account and the panel. Remove a channel to add a new one.");
    expect((within(channels).getByRole("button", { name: "Add channel" }) as HTMLButtonElement).disabled).toBe(true);
  });

  it("shows the errors of the API in the dialog, each one time", async () => {
    const api = await open("owner");
    api.on("POST /notification-channels", () => [422, { message: "This is not an address of Slack. It starts with https://hooks.slack.com/services/.", errors: { url: ["This is not an address of Slack. It starts with https://hooks.slack.com/services/."] } }]);
    fireEvent.click(within(await card()).getByRole("button", { name: "Add channel" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "#ops" } });
    fireEvent.change(within(dialog).getByLabelText("Webhook URL"), { target: { value: "https://example.com/x" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add channel" }));
    // The error is under the field, and the dialog stays open.
    expect(await within(dialog).findByText(/This is not an address of Slack\./)).toBeTruthy();
    expect(within(dialog).queryByRole("alert")).toBeNull();
    expect(within(dialog).getByLabelText("Webhook URL").getAttribute("aria-invalid")).toBe("true");

    // The limit of a scope shows one time.
    api.on("POST /notification-channels", () => [422, { message: "You can have 10 channels here. Remove a channel first.", errors: { scope: ["You can have 10 channels here. Remove a channel first."] } }]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Add channel" }));
    await waitFor(() => expect(within(dialog).getAllByRole("alert")).toHaveLength(1));
    expect(within(dialog).getByRole("alert").textContent).toBe("You can have 10 channels here. Remove a channel first.");

    // An error of one event shows one time, under the events.
    api.on("POST /notification-channels", () => [422, { message: "This channel cannot get this event.", errors: { "events.0": ["This channel cannot get this event."] } }]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Add channel" }));
    await waitFor(() => expect(within(dialog).queryByRole("alert")).toBeNull());
    expect(within(dialog).getAllByText("This channel cannot get this event.")).toHaveLength(1);
  });

  it("makes a new signing secret for a webhook and shows it one time", async () => {
    const api = await open("administrator");
    api.on("PATCH /notification-channels/*", (body) => ({ ...saved({ name: "Incident tool", scope: "panel", type: "webhook" }), ...(body as object), newSecret: undefined, secret: "n3w-s3cr3t" }));
    fireEvent.click(await within(await card()).findByRole("button", { name: "Actions for Incident tool" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Make a new signing secret/ }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    const secret = await screen.findByRole("dialog", { name: "Copy the signing secret" });
    expect(within(secret).getByLabelText("Signing secret").textContent).toBe("n3w-s3cr3t");
    expect(api.changes.at(-1)?.body).toMatchObject({ name: "Incident tool", newSecret: true });
    expect(api.changes.at(-1)?.body).not.toHaveProperty("url");
  });

  it("shows the channel of a sent message, with no button to send it again", async () => {
    await open("administrator", (api) => api.change<{ data: NotificationDelivery[] }>("/notifications?perPage=50", (list) => {
      list.data[0] = { ...list.data[0], state: "failed", channel: { id: "01m7cqzs80k09pgk0000000004", type: "discord", name: "Operations" }, recipient: "Operations" };
    }));
    const sent = (await screen.findByRole("heading", { name: "Sent notifications" })).closest(".card") as HTMLElement;
    const row = (await within(sent).findByText("Operations")).closest("tr")!;
    const via = (r: HTMLElement) => within(r).getAllByRole("cell")[3].textContent;
    expect(via(row)).toBe("Discord");
    expect(row.textContent).toContain("Failed");
    expect(within(row).queryByRole("button", { name: "Send again" })).toBeNull();
    const email = within(sent).getAllByText("reseller@example.com")[0].closest("tr")!;
    expect(via(email)).toBe("Email");
  });

  it("shows only the channel messages with the filter", async () => {
    const api = await open("administrator");
    api.on("GET /notifications?via=channel&perPage=50", () => ({ data: [], meta: { currentPage: 1, lastPage: 1, perPage: 50, total: 0 } }));
    const sent = (await screen.findByRole("heading", { name: "Sent notifications" })).closest(".card") as HTMLElement;
    await within(sent).findAllByText("reseller@example.com");
    fireEvent.change(within(sent).getByLabelText("Via"), { target: { value: "channel" } });
    expect(await within(sent).findByText("No messages.")).toBeTruthy();
    expect(within(sent).queryAllByText("reseller@example.com")).toHaveLength(0);
  });
});
