import { useState } from "react";
import { Link } from "react-router-dom";
import { addContainerImage, changeContainerImage, listContainerImages, removeContainerImage, shortDigest, type ContainerImage } from "../api/containerImages";
import { useAction, useLoad, useStore } from "../api/hooks";
import { readImageScan, scanContainerImage } from "../api/imageScans";
import { contextCustomers, inContext } from "../api/selectors";
import { joinCommand, splitCommand, track } from "../api/store";
import { Topbar } from "../components/Layout";
import { Card, Field, FormError, Modal, PageHeader, RowMenu, Status, TableWrap } from "../components/ui";
import { ImageScanCell } from "../features/ImageScans";
import { relativeTime } from "../lib/format";

/**
 * The container images of the customers (docs/container-images.md). A customer adds an image
 * from a registry, and the panel pins the digest of its tag. A website of the customer runs
 * the image in the gVisor sandbox, with the limits of its plan.
 */
export function ContainerImagesPage() {
  const state = useStore();
  const list = useLoad(listContainerImages, []);
  const images = (list.data?.images ?? []).filter((i) => inContext(state, i.customerId));
  const customers = contextCustomers(state);
  const showCustomer = customers.length > 1;
  const [adding, setAdding] = useState(false);
  const [editing, setEditing] = useState<ContainerImage | null>(null);
  const [removing, setRemoving] = useState<ContainerImage | null>(null);
  const [notice, setNotice] = useState("");
  const pull = useAction(changeContainerImage);
  const remove = useAction(removeContainerImage);
  const canAdd = list.data?.canAdd ?? false;
  const scansOn = list.data?.imageScansEnabled ?? false;
  // The card shows one error. An old error of a different action does not hide a new one.
  const clearErrors = () => {
    pull.clear();
    remove.clear();
  };

  const update = async (i: ContainerImage) => {
    setNotice("");
    remove.clear();
    const r = await pull.run(i.id, { tag: i.tag });
    if (!r.ok) return;
    list.reload();
    const { image, jobs } = r.value;
    // With no new digest, the websites that run an older version of the image get the current version again.
    setNotice(image.digest !== i.digest
      ? `${i.name}: the panel pinned the new digest ${shortDigest(image.digest)}. ${jobs === 1 ? "1 website gets it now." : `${jobs} websites get it now.`}`
      : jobs === 0
        ? `${i.name}: the tag ${i.tag} has no new digest.`
        : `${i.name}: the tag ${i.tag} has no new digest. ${jobs === 1 ? "1 website that runs an older version gets" : `${jobs} websites that run an older version get`} the current version now.`);
  };

  return (
    <>
      <Topbar />
      <main id="main" className="content content-wide">
        <PageHeader
          title="Container images"
          description="Run a website from a container image of your own, from a registry such as GitHub or GitLab. The panel pins each image to the digest of its tag. The website runs it in the gVisor sandbox, with the limits of its plan."
          actions={canAdd && <button type="button" className="btn btn-primary" onClick={() => setAdding(true)}>Add image</button>}
        />
        <div className="stack">
          {list.data && !canAdd && (
            <div className="alert alert-info"><p>Your plan does not include own container images. Ask your provider for a plan with them.</p></div>
          )}
          <Card title="Images">
            <div className="card-body" style={{ paddingBottom: 12 }}>
              <p className="muted">
                The image must answer HTTP on its port. It runs as the user of the website, with no capabilities and a read-only root file system. Write files to <code>/app</code> or <code>/tmp</code>.
                {" "}To use an image, select it as the runtime of a <Link to="/websites/new">new website</Link>.
              </p>
              <FormError error={list.error ?? pull.error ?? remove.error} />
              {notice && <p className="text-success small" role="status">{notice}</p>}
            </div>
            <TableWrap>
              <table>
                <thead>
                  <tr>
                    <th scope="col">Image</th>
                    <th scope="col">Digest</th>
                    <th scope="col">Port and command</th>
                    <th scope="col">Registry</th>
                    <th scope="col">Websites</th>
                    <th scope="col">Vulnerabilities</th>
                    <th scope="col"><span className="visually-hidden">Actions</span></th>
                  </tr>
                </thead>
                <tbody>
                  {images.map((i) => (
                    <tr key={i.id}>
                      <td>
                        <span className="cell-title">{i.name}</span>
                        <span className="cell-sub"><code>{i.reference}:{i.tag}</code></span>
                        {showCustomer && <span className="cell-sub">{i.customerName ?? "Removed customer"}</span>}
                      </td>
                      <td>
                        <code title={i.digest}>{shortDigest(i.digest)}</code>
                        {i.checkedAt && <span className="cell-sub">Checked {relativeTime(i.checkedAt)}</span>}
                      </td>
                      <td><code>{i.containerPort}</code><span className="cell-sub">{i.command.length ? <code>{joinCommand(i.command)}</code> : "Command of the image"}</span></td>
                      <td>{i.registryUsername ? <><Status tone="neutral">Private</Status><span className="cell-sub">User {i.registryUsername}</span></> : <Status tone="neutral">Public</Status>}</td>
                      <td>{i.websites}</td>
                      <td>
                        {/* A scan needs a website that runs the current version of the image. */}
                        <ImageScanCell
                          name={i.name}
                          summary={i.imageScan}
                          load={readImageScan}
                          scan={scansOn && i.websites > 0 ? async () => { const r = await scanContainerImage(i.id); list.reload(); void track(r.job).then(list.reload).catch(() => undefined); } : null}
                        />
                      </td>
                      <td className="cell-actions">
                        {/* Without the plan switch, the user can change only the name of an image, or remove it. The API refuses the other changes. */}
                        <RowMenu label={`Actions for the image ${i.name}`} actions={[
                          ...(canAdd ? [{ label: "Get the latest digest", disabled: pull.busy, onSelect: () => void update(i) }] : []),
                          { label: "Change", onSelect: () => setEditing(i) },
                          { label: "Remove", danger: true, onSelect: () => setRemoving(i) },
                        ]} />
                      </td>
                    </tr>
                  ))}
                  {list.data && images.length === 0 && <tr><td colSpan={7} className="muted">No container images.</td></tr>}
                  {list.loading && !list.data && <tr><td colSpan={7} className="muted">Loading…</td></tr>}
                </tbody>
              </table>
            </TableWrap>
          </Card>
        </div>
      </main>
      {adding && <ImageDialog onClose={() => setAdding(false)} onSaved={() => { setAdding(false); clearErrors(); list.reload(); }} />}
      {editing && <ImageDialog image={editing} nameOnly={!canAdd} onClose={() => setEditing(null)} onSaved={(jobs) => { setEditing(null); clearErrors(); list.reload(); setNotice(jobs ? `The change goes to ${jobs === 1 ? "1 website" : `${jobs} websites`} now.` : ""); }} />}
      {removing && (
        <Modal
          title={`Remove ${removing.name}?`}
          onClose={() => setRemoving(null)}
          footer={<><button type="button" className="btn" onClick={() => setRemoving(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={removing.websites > 0} onClick={async () => { const id = removing.id; setRemoving(null); pull.clear(); if ((await remove.run(id)).ok) list.reload(); }}>Remove image</button></>}
        >
          {removing.websites > 0
            ? <p>{removing.websites === 1 ? "1 website uses" : `${removing.websites} websites use`} this image. Change the runtime of each website first.</p>
            : <p>No website uses this image. The panel forgets the image and its sign-in. The registry keeps the image.</p>}
        </Modal>
      )}
    </>
  );
}

/**
 * Adds an image, or changes the name, the tag, the port, the start command and the sign-in of an
 * image. With nameOnly (a plan without own container images), it changes only the name.
 */
function ImageDialog({ image, nameOnly = false, onClose, onSaved }: { image?: ContainerImage; nameOnly?: boolean; onClose: () => void; onSaved: (jobs: number) => void }) {
  const state = useStore();
  const customers = contextCustomers(state);
  const [customerId, setCustomerId] = useState(() => customers.find((c) => c.id === state.session.contextId)?.id ?? customers[0]?.id ?? "");
  const chooseCustomer = !image && customers.length > 1;
  // The start command as text. A change sends the command only when the text changes, because
  // some commands have no exact text (see joinCommand). The field cannot change a command that
  // has no exact text.
  const args = image?.command ?? [];
  const startCommand = joinCommand(args);
  const back = splitCommand(startCommand);
  const exact = back.length === args.length && back.every((a, n) => a === args[n]);
  const [form, setForm] = useState({
    name: image?.name ?? "",
    reference: image?.reference ?? "",
    tag: image?.tag ?? "latest",
    containerPort: String(image?.containerPort ?? 8080),
    command: startCommand,
    private: !!image?.registryUsername,
    username: image?.registryUsername ?? "",
    password: "",
  });
  const add = useAction(addContainerImage);
  const change = useAction(changeContainerImage);
  const error = add.error ?? change.error;
  // The API gives the error of one argument of the start command as "command.N".
  const commandKeys = Object.keys(error?.fields ?? {}).filter((k) => k.startsWith("command."));
  const commandError = error?.fields.command ?? (commandKeys[0] ? error?.fields[commandKeys[0]] : undefined);
  const set = (k: keyof typeof form) => (e: React.ChangeEvent<HTMLInputElement>) => setForm({ ...form, [k]: e.target.type === "checkbox" ? e.target.checked : e.target.value });

  const submit = async () => {
    const portText = form.containerPort.trim();
    const containerPort = portText === "" ? 8080 : Number(portText);
    const command = form.command.trim() ? splitCommand(form.command) : [];
    const login = form.private ? { registryUsername: form.username.trim(), ...(form.password ? { registryPassword: form.password } : {}) } : { registryUsername: null };
    if (!image) {
      const r = await add.run({ customerId: customerId || undefined, name: form.name.trim(), reference: form.reference.trim(), tag: form.tag.trim(), containerPort, command, ...login });
      if (r.ok) onSaved(0);
      return;
    }
    const loginChanged = form.private !== !!image.registryUsername || form.username.trim() !== (image.registryUsername ?? "") || form.password !== "";
    const r = await change.run(image.id, nameOnly ? { name: form.name.trim() } : {
      name: form.name.trim(),
      ...(form.tag.trim() !== image.tag ? { tag: form.tag.trim() } : {}),
      ...(containerPort !== image.containerPort ? { containerPort } : {}),
      ...(exact && form.command !== startCommand ? { command } : {}),
      ...(loginChanged ? login : {}),
    });
    if (r.ok) onSaved(r.value.jobs);
  };

  return (
    <Modal
      wide
      title={image ? `Image ${image.name}` : "Add container image"}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="container-image" className="btn btn-primary" disabled={add.busy || change.busy}>{add.busy || change.busy ? "Checking the registry…" : image ? "Save image" : "Add image"}</button></>}
    >
      <form id="container-image" noValidate onSubmit={(e) => { e.preventDefault(); void submit(); }}>
        {/* The alert shows the error of a field that the form does not show, for example the sign-in error of the registry when the form has no sign-in fields. */}
        <FormError error={error} shown={nameOnly ? ["name", "plan"] : ["name", "reference", "tag", "containerPort", "command", ...commandKeys, "plan", ...(chooseCustomer ? ["customerId"] : []), ...(form.private ? ["registryUsername", "registryPassword"] : [])]} />
        {error?.fields.plan && <div className="alert alert-warning"><p>{error.fields.plan}</p></div>}
        {nameOnly && <div className="alert alert-info"><p>Your plan does not include own container images. You can change only the name.</p></div>}
        {chooseCustomer && (
          <Field label="Customer" error={error?.fields.customerId}>
            {(p) => (
              <select {...p} className="select" value={customerId} onChange={(e) => setCustomerId(e.target.value)}>
                {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            )}
          </Field>
        )}
        <Field label="Name" hint="A name for people, for example Shop API." error={error?.fields.name}>
          {(p) => <input {...p} className="input" value={form.name} onChange={set("name")} maxLength={100} />}
        </Field>
        {!nameOnly && (
          <>
            <div className="form-row">
              <Field label="Image" hint={image ? "To use a different image, add it as a new image." : <>With the registry and no tag, for example <code>ghcr.io/acme/shop</code>.</>} error={error?.fields.reference}>
                {(p) => <input {...p} className="input mono" value={form.reference} onChange={set("reference")} disabled={!!image} placeholder="ghcr.io/acme/shop" spellCheck={false} autoCapitalize="none" />}
              </Field>
              <Field label="Tag" hint="The panel pins the digest of this tag." error={error?.fields.tag}>
                {(p) => <input {...p} className="input mono" value={form.tag} onChange={set("tag")} spellCheck={false} autoCapitalize="none" />}
              </Field>
            </div>
            <div className="form-row">
              <Field label="HTTP port" hint="The port in the container. The default is 8080." error={error?.fields.containerPort}>
                {(p) => <input {...p} className="input mono" inputMode="numeric" value={form.containerPort} onChange={set("containerPort")} />}
              </Field>
              <Field label="Start command (optional)" hint={exact ? "Leave empty to use the command of the image. Quotes keep spaces." : <>The panel cannot show this start command as one line. Use <code>cf container-images set</code> with <code>--arg</code> to change it.</>} error={commandError}>
                {(p) => <input {...p} className="input mono" value={form.command} onChange={set("command")} readOnly={!exact} placeholder="node server.js" spellCheck={false} autoCapitalize="none" />}
              </Field>
            </div>
            <label className="check" style={{ margin: "6px 0 10px" }}>
              <input type="checkbox" checked={form.private} onChange={set("private")} />
              <span>The registry needs a sign-in</span>
            </label>
            {form.private && (
              <div className="form-row">
                <Field label="User name" error={error?.fields.registryUsername}>
                  {(p) => <input {...p} className="input mono" value={form.username} onChange={set("username")} autoComplete="off" spellCheck={false} autoCapitalize="none" />}
                </Field>
                <Field label="Password or token" hint={image?.registryUsername ? "Leave empty to keep the password." : "Use a token that can only read packages."} error={error?.fields.registryPassword}>
                  {(p) => <input {...p} className="input mono" type="password" value={form.password} onChange={set("password")} autoComplete="new-password" />}
                </Field>
              </div>
            )}
            <p className="muted small" style={{ marginTop: 10 }}>
              The panel keeps the password encrypted and does not show it again. The server gets the password only for the pull, and removes it after the pull.
              {image && image.websites > 0 && " A new digest, port or start command goes to each website of the image. If a website fails its health check, it keeps the old version."}
            </p>
          </>
        )}
      </form>
    </Modal>
  );
}
