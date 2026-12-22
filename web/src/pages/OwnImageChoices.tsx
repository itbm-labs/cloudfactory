import { listContainerImages } from "../api/containerImages";
import { useLoad } from "../api/hooks";
import { LoadError } from "../components/NotLoaded";

/**
 * The container images of the customer of a new website (docs/container-images.md), as more
 * options of the runtime picker. The page shows nothing when the customer has no images.
 */
export function OwnImageChoices({ customerId, imageId, onSelect }: { customerId: string; imageId: string; onSelect: (imageId: string) => void }) {
  const list = useLoad(listContainerImages, []);
  const own = (list.data?.images ?? []).filter((i) => i.customerId === customerId);
  if (own.length === 0) return <LoadError what="your container images" error={list.error} />;
  return (
    <fieldset className="radio-cards radio-cards-compact" style={{ marginTop: 12 }}>
      <legend>Own container images</legend>
      {own.map((i) => (
        <label key={i.id} className="radio-card">
          <input type="radio" name="runtime" checked={imageId === i.id} onChange={() => onSelect(i.id)} />
          <strong>{i.name}</strong>
          <span className="muted small"><code>{i.reference}:{i.tag}</code></span>
        </label>
      ))}
    </fieldset>
  );
}
