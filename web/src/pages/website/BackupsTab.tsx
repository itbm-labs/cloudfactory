import type { Website } from "../../api/types";
import { BackupSettingsCard } from "../../features/BackupSettingsCard";
import { BackupsPanel } from "../../features/BackupsPanel";

export function BackupsTab({ website }: { website: Website }) {
  return (
    <div className="stack">
      <BackupsPanel websiteId={website.id} />
      <BackupSettingsCard websiteId={website.id} />
    </div>
  );
}
