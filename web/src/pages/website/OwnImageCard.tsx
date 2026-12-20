import { useState } from "react";
import { Link } from "react-router-dom";
import { listContainerImages, shortDigest, type ContainerImageList } from "../../api/containerImages";
import { useAction, useLoad, useStore } from "../../api/hooks";
import { changeRuntime, revertRuntime } from "../../api/store";
import type { Website } from "../../api/types";
import { Card, FormError } from "../../components/ui";
import { jobActive } from "../../lib/labels";

/**
 * The image of a website that runs a container image of its customer (docs/container-images.md),
 * or a custom image that the panel does not list for the user. The owner can change to a
 * different image of the customer. Without the plan switch, the API refuses that change and the
 * update of the image, so the card does not offer them.
 */
export function OwnImageCard({ website }: { website: Website }) {
  const state = useStore();
  // A member with a list of websites cannot read the images of the customer (EnsureWebsiteList).
  const limited = state.session.user.limitedWebsites ?? false;
  const list = useLoad(() => (limited ? Promise.resolve<ContainerImageList>({ images: [], canAdd: false, imageScansEnabled: false }) : listContainerImages()), [limited]);
  const own = (list.data?.images ?? []).filter((i) => i.customerId === website.customerId);
  const current = own.find((i) => i.id === website.runtime.imageId);
  const canChange = list.data?.canAdd ?? false;
  // The previous image: an image of the customer, or an image that the panel lists for the user.
  const previous = website.runtime.previous && (own.find((i) => i.id === website.runtime.previous!.imageId) ?? state.images.find((i) => i.id === website.runtime.previous!.imageId));
  const [imageId, setImageId] = useState(website.runtime.imageId);
  const change = useAction(changeRuntime);
  const revert = useAction(revertRuntime);
  const busy = state.jobs.some((j) => j.websiteId === website.id && jobActive(j) && (j.title.startsWith("Change runtime") || j.title.startsWith("Update ")));
  const digest = website.runtime.digest;
  // A deploy built the image of the live release from a Dockerfile (docs/container-images.md).
  const built = website.runtime.builtRelease && (
    <div className="alert alert-info" style={{ marginTop: 10 }}>
      <p>The website runs the image of its live release, which a deploy built from a Dockerfile. It runs this image again after a deploy with build commands. Refer to the <Link to={`/websites/${website.id}/deploys`}>Deploys</Link> tab.</p>
    </div>
  );

  if (!current) {
    return (
      <Card title={website.runtime.ownImage ? "Container image" : "Image"}>
        <div className="card-body">
          <FormError error={list.error} />
          {list.loading && !list.data ? <p className="muted">Loading…</p> : (
            <>
              <FormError error={revert.error} />
              {/* A website that runs a built image keeps its own image for a deploy with build commands. */}
              {website.runtime.builtRelease
                ? <p>The own image of the website is the {website.runtime.ownImage ? "container image" : "custom image"} <code>{website.imageReference ?? "of an administrator"}</code>.</p>
                : website.runtime.ownImage
                  ? <p>The website runs the container image <code>{website.imageReference}</code> of the customer.</p>
                  : <p>The website runs the custom image <code>{website.imageReference ?? "of an administrator"}</code>. An administrator selected it.</p>}
              {built || (digest && <p className="muted small">Digest <code title={digest}>{shortDigest(digest)}</code></p>)}
              {website.runtime.behind && (
                <div className="alert alert-warning" style={{ marginTop: 10 }}>
                  <p>The website runs an older version of the image. The last update of the website failed, or the website moved to a different server or deployed during the update.{limited ? " Ask a manager of the account to update the image." : ""}</p>
                </div>
              )}
              {previous && <button type="button" className="btn" style={{ marginTop: 12 }} disabled={busy} onClick={() => void revert.run(website.id)}>Go back to {previous.name}</button>}
            </>
          )}
        </div>
      </Card>
    );
  }

  return (
    <Card title="Container image">
      <form className="card-body" onSubmit={(e) => { e.preventDefault(); void change.run(website.id, imageId); }}>
        <FormError error={change.error ?? revert.error} />
        <p><strong>{current.name}</strong> · <code>{current.reference}:{current.tag}</code></p>
        {built || (
          <p className="muted small" style={{ marginTop: 6 }}>
            The website runs the digest <code title={digest ?? current.digest}>{shortDigest(digest ?? current.digest)}</code>{website.runtime.behind ? "" : <> on port <code>{current.containerPort}</code></>}.
          </p>
        )}
        {website.runtime.behind && (
          <div className="alert alert-warning" style={{ marginTop: 10 }}>
            <p>
              The website runs an older version of the image. The last update of the website failed, or the website moved to a different server or deployed during the update.
              {" "}{canChange
                ? <>Look at the jobs of the website, then select <strong>Get the latest digest</strong> on the <Link to="/container-images">Container images</Link> page again. The website then gets the current version.</>
                : "Your plan does not include own container images, so the panel cannot update the image."}
            </p>
          </div>
        )}
        {canChange && own.length > 1 && (
          <fieldset className="radio-cards" style={{ marginTop: 12 }}>
            <legend>Images of the customer</legend>
            {own.map((i) => (
              <label key={i.id} className="radio-card">
                <input type="radio" name="own-image" checked={imageId === i.id} onChange={() => setImageId(i.id)} />
                <span>
                  <strong>{i.name}</strong>
                  <span>{i.id === website.runtime.imageId ? "Current · " : ""}{i.tag}</span>
                </span>
              </label>
            ))}
          </fieldset>
        )}
        {canChange && <p className="hint" style={{ marginTop: 10 }}>To get a new version of the image, select <strong>Get the latest digest</strong> on the <Link to="/container-images">Container images</Link> page. The panel starts the new version on a copy, does a health check, and then switches.</p>}
        <div className="btn-group" style={{ marginTop: 14 }}>
          {canChange && own.length > 1 && <button type="submit" className="btn btn-primary" disabled={imageId === website.runtime.imageId || busy}>{busy ? "Changing…" : "Change image"}</button>}
          {previous && <button type="button" className="btn" disabled={busy} onClick={() => void revert.run(website.id)}>Go back to {previous.name}</button>}
        </div>
      </form>
    </Card>
  );
}
