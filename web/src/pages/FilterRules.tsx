import { ArrowUpRight } from "lucide-react";
import type { Mailbox } from "../api/types";
import { Modal } from "../components/ui";

/** The page of the filter rules in the webmail (Bulwark). */
export const filterRulesUrl = (mailHost: string) => `https://${mailHost}/settings/filters`;

/**
 * The filter rules of a mailbox. The user of the mailbox makes them in the webmail, because the
 * webmail keeps them in a Sieve script with its own data, and only the webmail changes that data.
 */
export function FilterRulesDialog({ mailbox, mailHost, onClose }: { mailbox: Mailbox; mailHost: string; onClose: () => void }) {
  return (
    <Modal
      title={`Filter rules of ${mailbox.address}`}
      onClose={onClose}
      footer={<>
        <button type="button" className="btn" onClick={onClose}>Close</button>
        <a className="btn btn-primary" href={filterRulesUrl(mailHost)} target="_blank" rel="noreferrer">
          Open the filter rules <ArrowUpRight size={16} aria-hidden="true" />
          <span className="visually-hidden">(opens the webmail in a new tab)</span>
        </a>
      </>}
    >
      <p style={{ marginTop: 0 }}>
        The mail server applies the filter rules to each new message of the mailbox. A rule can move or copy a message to a folder, mark or tag it, forward it to a different address, refuse it, or delete it.
      </p>
      <p>
        The user of the mailbox makes the filter rules in the webmail, in Settings and then Filters. Sign in with the full address <strong>{mailbox.address}</strong> and the password of the mailbox.
      </p>
      <p className="muted" style={{ marginBottom: 0 }}>The filter rules continue to work when you turn on the autoresponder in the panel or in the webmail.</p>
    </Modal>
  );
}
