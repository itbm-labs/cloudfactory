import { Navigate, Outlet, Route, Routes, useLocation } from "react-router-dom";
import { useStore } from "./api/hooks";
import { retryLoad, signOut } from "./api/store";
import { BrandTheme } from "./components/Brand";
import { Layout } from "./components/Layout";
import { GitHubConnectedPage } from "./features/GitHubApp";
import { PanelLanguage } from "./i18n/Language";
import { HOME, canOpen } from "./lib/roles";
import { AccountPage } from "./pages/AccountPage";
import { AlertsPage } from "./pages/AlertsPage";
import { AppsPage } from "./pages/AppsPage";
import { BackupsPage } from "./pages/BackupsPage";
import { BrandPage } from "./pages/BrandPage";
import { CertificatesPage } from "./pages/CertificatesPage";
import { ContainerImagesPage } from "./pages/ContainerImagesPage";
import { CustomersPage } from "./pages/CustomersPage";
import { DatabasesPage } from "./pages/DatabasesPage";
import { DnsPage } from "./pages/DnsPage";
import { EmailPage } from "./pages/EmailPage";
import { NetworksPage } from "./pages/NetworksPage";
import { FilesPage } from "./pages/FilesPage";
import { ImportsPage } from "./pages/ImportsPage";
import { JobsPage } from "./pages/JobsPage";
import { LoginPage } from "./pages/LoginPage";
import { NewWebsitePage } from "./pages/NewWebsitePage";
import { OpenWebsitePage } from "./pages/OpenWebsitePage";
import { OverviewPage } from "./pages/OverviewPage";
import { NetworkPage } from "./pages/NetworkPage";
import { ForgotPasswordPage, ResetPasswordPage } from "./pages/PasswordResetPages";
import { PlansPage } from "./pages/PlansPage";
import { ServerGroupsPage } from "./pages/ServerGroupsPage";
import { ServerProvidersPage } from "./pages/ServerProvidersPage";
import { ServersPage } from "./pages/ServersPage";
import { SetPasswordPage } from "./pages/SetPasswordPage";
import { SetTotpPage } from "./pages/SetTotpPage";
import { PluginFramePage } from "./pages/PluginFramePage";
import { PacksPage } from "./pages/PacksPage";
import { PluginsPage } from "./pages/PluginsPage";
import { ProjectsPage } from "./pages/ProjectsPage";
import { SettingsPage } from "./pages/SettingsPage";
import { SetupPage } from "./pages/SetupPage";
import { SsoPage } from "./pages/SsoPage";
import { StoragePage } from "./pages/StoragePage";
import { TeamPage } from "./pages/TeamPage";
import { UpdatesPage } from "./pages/UpdatesPage";
import { UptimePage } from "./pages/UptimePage";
import { WebsiteDetailPage } from "./pages/WebsiteDetailPage";
import { WebsitesPage } from "./pages/WebsitesPage";

function RequireSignIn({ children }: { children: React.ReactNode }) {
  const state = useStore();
  const location = useLocation();
  if (!state.session.signedIn) return <Navigate to="/login" state={{ from: location }} replace />;
  if (state.session.loading) return <main id="main" className="content"><p className="muted" role="status">Loading…</p></main>;
  // The first load failed, so the panel has no data and does not know the user. Before, the
  // panel showed empty pages with the menu of a website owner.
  if (state.session.loadError && !state.session.user.id) {
    return (
      <main id="main" className="content" style={{ maxWidth: 640 }}>
        <div className="alert alert-danger alert-stack" role="alert">
          <p><strong>The panel could not load its data.</strong> {state.session.loadError}</p>
          <p>The panel API can be busy or stopped. Try again in a moment. If the error stays, look at the service <code>cf-panel-api</code> on the panel server.</p>
          <div className="btn-group">
            <button type="button" className="btn btn-primary" onClick={() => void retryLoad()}>Try again</button>
            <button type="button" className="btn" onClick={() => signOut()}>Sign out</button>
          </div>
        </div>
      </main>
    );
  }
  // Audit finding B5: a temporary password gives access only to the form for a new password.
  if (state.session.mustChangePassword) return <SetPasswordPage />;
  // Second audit, finding F09: an administrator or a reseller sets up TOTP first.
  if (state.session.totpSetupRequired) return <SetTotpPage />;
  return children;
}

/** Each console has only its own pages. A different page sends the user to the first page of the console. */
function RoleGuard() {
  const { role, scopes, limitedWebsites } = useStore().session.user;
  const { pathname } = useLocation();
  if (!canOpen(role, pathname, scopes, limitedWebsites)) return <Navigate to={HOME[role]} replace />;
  return <Outlet />;
}

function Home() {
  return <Navigate to={HOME[useStore().session.user.role]} replace />;
}

export function App() {
  return (
    <>
      <BrandTheme />
      <PanelLanguage />
      <Routes>
        <Route path="/login" element={<LoginPage />} />
        <Route path="/forgot-password" element={<ForgotPasswordPage />} />
        <Route path="/reset-password" element={<ResetPasswordPage />} />
        <Route path="/sso" element={<SsoPage />} />
        <Route element={<RequireSignIn><Layout /></RequireSignIn>}>
          <Route element={<RoleGuard />}>
            <Route index element={<Home />} />
            <Route path="overview" element={<OverviewPage />} />
            <Route path="setup" element={<SetupPage />} />
            <Route path="network" element={<NetworkPage />} />
            <Route path="servers" element={<ServersPage />} />
            <Route path="servers/:id" element={<ServersPage />} />
            <Route path="server-groups" element={<ServerGroupsPage />} />
            <Route path="server-providers" element={<ServerProvidersPage />} />
            <Route path="updates" element={<UpdatesPage />} />
            <Route path="customers" element={<CustomersPage />} />
            <Route path="customers/:tab" element={<CustomersPage />} />
            <Route path="plans" element={<PlansPage />} />
            <Route path="imports" element={<ImportsPage />} />
            <Route path="imports/:id" element={<ImportsPage />} />
            <Route path="websites" element={<WebsitesPage />} />
            <Route path="websites/new" element={<NewWebsitePage />} />
            <Route path="websites/:id" element={<WebsiteDetailPage />} />
            <Route path="websites/:id/open" element={<OpenWebsitePage />} />
            <Route path="websites/:id/:tab" element={<WebsiteDetailPage />} />
            <Route path="projects" element={<ProjectsPage />} />
            <Route path="files" element={<FilesPage />} />
            <Route path="databases" element={<DatabasesPage />} />
            <Route path="storage" element={<StoragePage />} />
            <Route path="email" element={<EmailPage />} />
            <Route path="dns" element={<DnsPage />} />
            <Route path="dns/:id" element={<DnsPage />} />
            <Route path="certificates" element={<CertificatesPage />} />
            <Route path="certificates/:id" element={<CertificatesPage />} />
            <Route path="networks" element={<NetworksPage />} />
            <Route path="backups" element={<BackupsPage />} />
            <Route path="apps" element={<AppsPage />} />
            <Route path="container-images" element={<ContainerImagesPage />} />
            <Route path="jobs" element={<JobsPage />} />
            <Route path="alerts" element={<AlertsPage />} />
            <Route path="uptime" element={<UptimePage />} />
            <Route path="account" element={<AccountPage />} />
            <Route path="brand" element={<BrandPage />} />
            <Route path="settings" element={<SettingsPage />} />
            <Route path="settings/:tab" element={<SettingsPage />} />
            <Route path="github/connected" element={<GitHubConnectedPage />} />
            <Route path="team" element={<TeamPage />} />
            <Route path="packs" element={<PacksPage />} />
            <Route path="plugins" element={<PluginsPage />} />
            <Route path="plugin/:pluginId/:pageId" element={<PluginFramePage />} />
            <Route path="*" element={<Home />} />
          </Route>
        </Route>
      </Routes>
    </>
  );
}
