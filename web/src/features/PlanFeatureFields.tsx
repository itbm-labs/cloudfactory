import { useLoad } from "../api/hooks";
import { listPlanFeatures, type PlanFeature, type PlanFeatureValues } from "../api/planFeatures";
import { LoadError } from "../components/NotLoaded";
import { Card, Field, Status } from "../components/ui";
import { bytes, GB } from "../lib/format";

/** The features of the plan of an account: each switch with "Included" or "Not included", and each limit. */
export function PlanFeatureList({ values }: { values: PlanFeatureValues }) {
  const features = useLoad(listPlanFeatures, []);
  const list = features.data ?? [];
  if (features.error) return <LoadError what="the features of the plan" error={features.error} />;
  if (list.length === 0) return null;
  const value = (f: PlanFeature) => values[f.key] ?? f.default;
  return (
    <Card title="Features of the plan">
      <div className="card-body">
        <table className="kv kv-wrap">
          <tbody>
            {list.map((f) => (
              <tr key={f.key}>
                <th scope="row">{f.label}<span className="cell-sub">{f.description}</span></th>
                <td>
                  {f.kind === "switch"
                    ? (value(f) === true ? <Status tone="success">Included</Status> : <Status tone="neutral">Not included</Status>)
                    : f.unit === "bytes" ? bytes(Number(value(f))) : String(value(f))}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Card>
  );
}

/**
 * The inputs of the features of a plan: a check box for each switch and a number for each
 * limit. A limit in bytes is in GB. The error of a feature is in "features.KEY".
 */
export function PlanFeatureFields({ features, values, errors, onChange }: {
  features: PlanFeature[];
  values: PlanFeatureValues;
  errors?: Record<string, string>;
  onChange: (values: PlanFeatureValues) => void;
}) {
  if (features.length === 0) return null;
  const value = (f: PlanFeature) => values[f.key] ?? f.default;
  const set = (key: string, v: boolean | number) => onChange({ ...values, [key]: v });
  const switches = features.filter((f) => f.kind === "switch");
  const limits = features.filter((f) => f.kind === "limit");
  return (
    <fieldset className="form-section">
      <legend>Features</legend>
      <p className="hint">The features that a customer with the plan can use, and their limits.</p>
      {switches.length > 0 && (
        <div className="checkbox-list" style={{ marginBottom: 12 }}>
          {switches.map((f) => (
            <label key={f.key} className="check">
              <input type="checkbox" checked={value(f) === true} onChange={(e) => set(f.key, e.target.checked)} />
              <span>{f.label}<span className="cell-sub">{f.description}</span></span>
              {errors?.[`features.${f.key}`] && <span className="error">{errors[`features.${f.key}`]}</span>}
            </label>
          ))}
        </div>
      )}
      {limits.length > 0 && (
        <div className="form-row">
          {limits.map((f) => {
            const gb = f.unit === "bytes";
            const label = gb ? `${f.label} (GB)` : f.unit === "per-second" ? `${f.label} (each second)` : f.label;
            return (
              <Field key={f.key} label={label} hint={f.description} error={errors?.[`features.${f.key}`]}>
                {(p) => (
                  <input
                    {...p}
                    className="input"
                    type="number"
                    min={0}
                    step={gb ? "any" : 1}
                    value={gb ? +(Number(value(f)) / GB).toFixed(2) : Number(value(f))}
                    onChange={(e) => set(f.key, gb ? Math.round(+e.target.value * GB) : Math.round(+e.target.value))}
                  />
                )}
              </Field>
            );
          })}
        </div>
      )}
    </fieldset>
  );
}
