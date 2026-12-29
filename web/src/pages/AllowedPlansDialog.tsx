// The plans that a reseller can give to its customers (docs/resellers.md#plans).

import { useState } from "react";
import { givablePlans, plansOfReseller, setAllowedPlans } from "../api/customerTree";
import { useAction, useStore } from "../api/hooks";
import { plansUnder } from "../api/resellerPlans";
import type { Customer } from "../api/types";
import { notLoaded, NotLoaded } from "../components/NotLoaded";
import { FormError, Modal } from "../components/ui";

/**
 * Sets the allowed plans of a reseller: an administrator, or the direct reseller. A reseller can
 * allow only the plans that it can give itself. An administrator can allow each plan of the panel
 * for a reseller of the panel, and for a sub-reseller only the plans that the reseller above can
 * give: the API refuses each other plan. The reseller can always give its own plan and the plans
 * that it makes, so the list does not show them.
 */
export function AllowedPlansDialog({ customer, onClose }: { customer: Customer; onClose: () => void }) {
  const state = useStore();
  const missing = notLoaded(state, "plans");
  const admin = state.session.user.role === "administrator";
  const own = state.plans.find((p) => p.id === customer.planId);
  const offered = !admin ? givablePlans(state) : customer.resellerId ? plansOfReseller(state, customer.resellerId) : plansUnder(state, null);
  const plans = offered.filter((p) => p.id !== customer.planId && p.resellerId !== customer.id);
  const [selected, setSelected] = useState(() => new Set(customer.allowedPlanIds ?? []));
  const save = useAction(setAllowedPlans);
  const toggle = (id: string, on: boolean) => setSelected((s) => {
    const next = new Set(s);
    if (on) next.add(id);
    else next.delete(id);
    return next;
  });
  return (
    <Modal
      title={`Allowed plans of ${customer.name}`}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="allowed-plans" className="btn btn-primary" disabled={save.busy || missing}>Save</button></>}
    >
      <form id="allowed-plans" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if (missing) return;
        // Only the plans of the list: the API always adds the own plan of the reseller.
        if ((await save.run(customer.id, plans.filter((p) => selected.has(p.id)).map((p) => p.id))).ok) onClose();
      }}>
        <FormError error={save.error} />
        {missing ? <p><NotLoaded /></p> : plans.length > 0 ? (
          <fieldset className="checkbox-list">
            <legend>Plans that {customer.name} can give to its customers</legend>
            {plans.map((p) => <label key={p.id} className="check"><input type="checkbox" checked={selected.has(p.id)} onChange={(e) => toggle(p.id, e.target.checked)} />{p.name}</label>)}
          </fieldset>
        ) : <p className="muted">There is no other plan that you can allow.</p>}
        <p className="muted small" style={{ marginTop: 14 }}>
          {customer.name} can always give its own plan{own ? `, ${own.name},` : ""} and the plans that it makes. Its customers see the name of each plan that they get.
        </p>
      </form>
    </Modal>
  );
}
