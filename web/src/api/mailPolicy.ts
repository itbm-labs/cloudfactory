// The policy of a mail domain: the catch-all address and the sender rules. The catch-all
// address is in the state of the store (MailDomain.catchAll). The dialogs load the sender rules
// when they open, so the rules are not in the state of the store.
//
// Each change starts a job that sends all of the policy of the domain to the mail server. When
// the job fails, the panel puts back the policy from before the change.

import * as live from "./live";
import { ApiError, track } from "./store";

/** block: the mail server refuses the mail of the sender. allow: the spam filter does not check it. */
export type SenderAction = "allow" | "block";

export interface MailSenderRule {
  id: string;
  mailDomainId: string;
  /** Null: the rule is for all addresses of the domain. */
  mailboxId: string | null;
  /** The address of the mailbox, or "@" and the domain for a rule of the domain. */
  address: string;
  /** A mail address, or "@" and a domain for all addresses of that domain. */
  sender: string;
  action: SenderAction;
  createdAt: string;
}

export interface SenderRulesInput {
  senders: string[];
  action: SenderAction;
  /** Null: the rules are for all addresses of the domain. */
  mailboxId: string | null;
}

/** A mail domain has at most this number of sender rules (MailSenderRule::MAX_PER_DOMAIN). */
export const MAX_SENDER_RULES = 500;

/** One request adds rules for at most this number of senders (MailSenderRule::MAX_PER_REQUEST). */
export const MAX_SENDERS_PER_REQUEST = 100;

/** The ref of each job that sends the policy of the mail domain to the mail server. */
export const mailDomainJobRef = (id: string) => `mail-domain:${id}`;

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields);
    throw e;
  }
}

const q = (s: string) => encodeURIComponent(s);

/** The order of the API: the rules of the domain first, then the rules of each mailbox by its local part, then by sender. */
export function sortSenderRules(rules: MailSenderRule[]): MailSenderRule[] {
  // The local part of a rule of the domain is "".
  const key = (r: MailSenderRule) => r.address.slice(0, r.address.lastIndexOf("@"));
  const order = (a: string, b: string) => (a < b ? -1 : a > b ? 1 : 0);
  return [...rules].sort((a, b) => order(key(a), key(b)) || order(a.sender, b.sender));
}

/** Sets the catch-all address: the local part of an active mailbox or an active alias of the domain. Null turns it off. */
export function setCatchAll(domainId: string, localPart: string | null): Promise<void> {
  return call(async () => {
    // The same address as before also starts a job: it sends the policy to the mail server again.
    const r = await live.request<{ mailDomain: live.ApiMailDomain; job: live.ApiJob }>("PUT", `/mail/domains/${q(domainId)}/catch-all`, { localPart });
    void track(r.job);
  });
}

/** Reads the sender rules of a mail domain and of its mailboxes. */
export function getSenderRules(domainId: string): Promise<MailSenderRule[]> {
  return call(async () => (await live.request<{ data: MailSenderRule[] }>("GET", `/mail/domains/${q(domainId)}/sender-rules`)).data);
}

/** Adds rules with one action for some senders, for the domain or for one of its mailboxes. */
export function addSenderRules(domainId: string, input: SenderRulesInput): Promise<MailSenderRule[]> {
  return call(async () => {
    const r = await live.request<{ senderRules: MailSenderRule[]; job: live.ApiJob }>("POST", `/mail/domains/${q(domainId)}/sender-rules`, input);
    void track(r.job);
    return r.senderRules;
  });
}

/** Removes a sender rule. */
export function removeSenderRule(id: string): Promise<void> {
  return call(async () => {
    const r = await live.request<{ job: live.ApiJob }>("DELETE", `/mail/sender-rules/${q(id)}`);
    void track(r.job);
  });
}
