package packs

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"regexp"
	"slices"
	"strings"

	"github.com/itbm/cloudfactory/agent/internal/cron"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

const (
	// Contract3 is the third version of the manifest format. It has the keys of Contract2 and
	// the kind "app". A runtime pack and a database pack can use it too.
	Contract3 = "cf-pack/3"
	// KindApp is a pack that adds an app, for example Joomla, that the panel installs in a new
	// website (cf-pack/3). It has the object "app" and no images.
	KindApp = "app"
	// AppContract is the version of the contract of an app pack: the keys of the object "app",
	// and what the panel and the agent do and give to install the app (docs/packs.md).
	AppContract = "cf-app/1"
	// EngineNone is the database engine of an app that keeps its data in its files.
	EngineNone = "none"
	// DefaultStartTimeout is the time in seconds that the agent waits for the health check of
	// an app after a start, when the app gives no time.
	DefaultStartTimeout = "300"
)

// App is the app of an app pack (cf-app/1). Parse fills in the defaults: an app with no
// databases has the engine "none", an archive has the path "." and the strip "0", the paths
// are "/", and the start timeout is 300 seconds. An app with a PHP runtime has the document
// root "public" by default.
type App struct {
	Contract string `json:"contract"`
	// Version is the version of the app, for example "6.2.1".
	Version string `json:"version"`
	// Runtimes are the runtimes that the app can use. The first is the default. All are PHP
	// runtimes, or there is one runtime: node or python.
	Runtimes []AppRuntime `json:"runtimes"`
	// Databases are the database engines that the customer can select. The first is the
	// default.
	Databases []AppDatabase `json:"databases"`
	// Fields are the values that the panel asks the customer for.
	Fields []string `json:"fields"`
	// Secrets are the names of more secrets: each one gives {secret.NAME}.
	Secrets []string `json:"secrets"`
	// MinMemory and MinDisk are the smallest limits of the website in MiB, or "".
	MinMemory     string    `json:"minMemory,omitempty"`
	MinDisk       string    `json:"minDisk,omitempty"`
	DocumentRoot  string    `json:"documentRoot,omitempty"`
	PHPExtensions []string  `json:"phpExtensions"`
	Archives      []Archive `json:"archives"`
	// Build runs in a build container before the start, and Setup runs in the container of the
	// website after the start. Start is the start command of a node or python website.
	Build       []string          `json:"build"`
	Start       string            `json:"start,omitempty"`
	Environment map[string]string `json:"environment"`
	Setup       []string          `json:"setup"`
	Cron        []AppCron         `json:"cron"`
	// Backup runs in the container of the website before each backup of the files, and
	// Restore runs after each restore of the files.
	Backup         []string `json:"backup"`
	Restore        []string `json:"restore"`
	AdminPath      string   `json:"adminPath"`
	Health         string   `json:"health"`
	HealthContains string   `json:"healthContains,omitempty"`
	StartTimeout   string   `json:"startTimeout"`
}

// AppRuntime is one runtime of an app and the versions of it that the app can use.
type AppRuntime struct {
	Runtime  string   `json:"runtime"`
	Versions []string `json:"versions"`
}

// AppDatabase is one database engine of an app: "mariadb", "postgresql", "none" or the engine
// of a database pack, and the environment variables that the website gets with the engine.
type AppDatabase struct {
	Engine      string            `json:"engine"`
	Environment map[string]string `json:"environment"`
}

// Archive is a file that the agent downloads, checks and unpacks in /app.
type Archive struct {
	URL    string `json:"url"`
	SHA256 string `json:"sha256"`
	// Path is the directory in /app, for example "public". "." is /app.
	Path string `json:"path"`
	// Strip is the number of directories that the agent removes from the start of each name.
	Strip string `json:"strip"`
}

// AppCron is a cron job that the panel adds to the website.
type AppCron struct {
	Schedule string `json:"schedule"`
	Command  string `json:"command"`
}

// IsApp reports whether the pack adds an app.
func (m Manifest) IsApp() bool { return m.Kind == KindApp && m.App != nil }

// PHP reports whether the runtimes of the app are PHP runtimes.
func (a App) PHP() bool {
	return len(a.Runtimes) > 0 && validate.IsPHPRuntime(a.Runtimes[0].Runtime)
}

var appKeys = []string{"contract", "version", "runtimes", "databases", "fields", "secrets", "minMemory", "minDisk", "documentRoot",
	"phpExtensions", "archives", "build", "start", "environment", "setup", "cron", "backup", "restore", "adminPath", "health",
	"healthContains", "startTimeout"}

// placeholderRE finds a placeholder of a value of the environment: lower-case ASCII letters
// in braces, with one dot between two words. Other text in braces stays as it is.
var placeholderRE = regexp.MustCompile(`\{([a-z]+(\.[a-z]+)*)\}`)

// parseApp reads and checks the object app of an app pack (cf-app/1).
func parseApp(raw json.RawMessage, a *App) error {
	var probe map[string]json.RawMessage
	if err := json.Unmarshal(raw, &probe); err != nil || probe == nil {
		return errors.New("app is not a JSON object")
	}
	if v, ok := probe["contract"]; ok {
		if err := str(v, &a.Contract); err != nil {
			return fmt.Errorf("app.contract: %w", err)
		}
	}
	if a.Contract != AppContract {
		return fmt.Errorf("the app contract %q is not known; this agent reads %q", a.Contract, AppContract)
	}
	fields, err := object(raw, "app", appKeys...)
	if err != nil {
		return err
	}
	var errs []error
	add := func(err error) {
		if err != nil {
			errs = append(errs, err)
		}
	}
	for _, f := range []struct {
		key string
		to  *string
	}{{"version", &a.Version}, {"minMemory", &a.MinMemory}, {"minDisk", &a.MinDisk}, {"documentRoot", &a.DocumentRoot}, {"start", &a.Start},
		{"adminPath", &a.AdminPath}, {"health", &a.Health}, {"healthContains", &a.HealthContains}, {"startTimeout", &a.StartTimeout}} {
		if v, ok := fields[f.key]; ok {
			if err := str(v, f.to); err != nil {
				add(fmt.Errorf("app.%s: %w", f.key, err))
			} else if *f.to == "" {
				add(fmt.Errorf("app.%s cannot be empty", f.key))
			}
		}
	}
	if _, ok := fields["version"]; !ok {
		add(errors.New("app.version is necessary"))
	} else if a.Version != "" {
		add(prefix("app.version", validate.PackImageVersion(a.Version)))
	}

	// The runtimes.
	php := false
	if v, ok := fields["runtimes"]; !ok {
		add(errors.New("app.runtimes is necessary"))
	} else if list, err := objects(v, "app.runtimes", 1, validate.AppRuntimes()); err != nil {
		add(err)
	} else {
		for n, item := range list {
			what := fmt.Sprintf("app.runtimes[%d]", n)
			rt, err := parseAppRuntime(item, what)
			if err != nil {
				add(err)
				continue
			}
			if slices.ContainsFunc(a.Runtimes, func(o AppRuntime) bool { return o.Runtime == rt.Runtime }) {
				add(fmt.Errorf("the runtime %q is in app.runtimes two times", rt.Runtime))
			}
			a.Runtimes = append(a.Runtimes, rt)
		}
		php = a.PHP()
		for _, rt := range a.Runtimes {
			if validate.IsPHPRuntime(rt.Runtime) != php || (!php && len(a.Runtimes) > 1) {
				add(errors.New("app.runtimes: give PHP runtimes only, or one runtime: node or python"))
				break
			}
		}
	}

	// The values that the panel asks for or makes. The placeholders of the environment need
	// them.
	if v, ok := fields["fields"]; ok {
		list, err := strings_(v, "app.fields", 0, validate.AppFields())
		add(err)
		for _, s := range list {
			add(prefix("app.fields", validate.AppField(s)))
		}
		add(unique("app.fields", list))
		a.Fields = list
	}
	if v, ok := fields["secrets"]; ok {
		list, err := strings_(v, "app.secrets", 0, validate.MaxAppSecrets)
		add(err)
		for _, s := range list {
			add(prefix("app.secrets", validate.AppSecretName(s)))
		}
		add(unique("app.secrets", list))
		a.Secrets = list
	}

	// The settings of the website.
	if a.MinMemory != "" {
		add(prefix("app.minMemory", validate.AppMemory(a.MinMemory)))
	}
	if a.MinDisk != "" {
		add(prefix("app.minDisk", validate.AppDisk(a.MinDisk)))
	}
	if _, ok := fields["documentRoot"]; ok && !php {
		add(errors.New("app.documentRoot is for a PHP runtime only"))
	} else if a.DocumentRoot != "" {
		add(prefix("app.documentRoot", validate.AppDirectory(a.DocumentRoot)))
	} else if php {
		a.DocumentRoot = "public"
	}
	if v, ok := fields["phpExtensions"]; ok {
		if !php {
			add(errors.New("app.phpExtensions is for a PHP runtime only"))
		}
		list, err := strings_(v, "app.phpExtensions", 0, validate.AppPHPExtensions())
		add(err)
		for _, s := range list {
			add(prefix("app.phpExtensions", validate.AppPHPExtension(s)))
		}
		add(unique("app.phpExtensions", list))
		a.PHPExtensions = list
	}

	// The environment and the database engines. A database placeholder needs a database: it is
	// in the environment of an engine that is not "none", or in the environment of the app
	// when no engine is "none".
	a.Databases = []AppDatabase{{Engine: EngineNone, Environment: map[string]string{}}}
	if v, ok := fields["databases"]; ok {
		a.Databases = nil
		list, err := objects(v, "app.databases", 1, validate.MaxAppEngines)
		add(err)
		for n, item := range list {
			db, err := a.parseDatabase(item, fmt.Sprintf("app.databases[%d]", n))
			add(err)
			if slices.ContainsFunc(a.Databases, func(o AppDatabase) bool { return o.Engine == db.Engine }) {
				add(fmt.Errorf("the engine %q is in app.databases two times", db.Engine))
			}
			a.Databases = append(a.Databases, db)
		}
	}
	a.Environment = map[string]string{}
	if v, ok := fields["environment"]; ok {
		none := len(a.Databases) == 0 || slices.ContainsFunc(a.Databases, func(o AppDatabase) bool { return o.Engine == EngineNone })
		a.Environment, err = a.parseEnvironment(v, "app.environment", !none)
		add(err)
	}
	for n, db := range a.Databases {
		names := map[string]bool{}
		for name := range a.Environment {
			names[name] = true
		}
		for name := range db.Environment {
			names[name] = true
		}
		if len(names) > validate.MaxAppEnvironment {
			add(fmt.Errorf("app.databases[%d]: the website gets %d environment variables with this engine; the limit is %d", n, len(names), validate.MaxAppEnvironment))
		}
	}

	// The files and the commands.
	if v, ok := fields["archives"]; ok {
		list, err := objects(v, "app.archives", 0, validate.MaxAppArchives)
		add(err)
		for n, item := range list {
			ar, err := parseArchive(item, fmt.Sprintf("app.archives[%d]", n))
			add(err)
			a.Archives = append(a.Archives, ar)
		}
	}
	for _, c := range []struct {
		key string
		to  *[]string
		max int
	}{{"build", &a.Build, validate.MaxAppCommands}, {"setup", &a.Setup, validate.MaxAppCommands},
		{"backup", &a.Backup, validate.MaxAppHookCommands}, {"restore", &a.Restore, validate.MaxAppHookCommands}} {
		*c.to, err = commands(fields, c.key, c.max)
		add(err)
	}
	switch _, ok := fields["start"]; {
	case php && ok:
		add(errors.New("app.start is for node and python only: a PHP website has no start command"))
	case !php && !ok && len(a.Runtimes) > 0:
		add(errors.New("app.start is necessary for node and python"))
	case a.Start != "":
		add(commandLine("app.start", a.Start, true))
	}
	if (slices.Contains(a.Fields, "adminUser") || slices.Contains(a.Fields, "adminEmail")) && len(a.Setup) == 0 {
		add(errors.New("app.setup: an app with the field adminUser or adminEmail makes the administrator in setup"))
	}
	if v, ok := fields["cron"]; ok {
		list, err := objects(v, "app.cron", 0, validate.MaxAppCronJobs)
		add(err)
		for n, item := range list {
			job, err := parseCron(item, fmt.Sprintf("app.cron[%d]", n))
			add(err)
			a.Cron = append(a.Cron, job)
		}
	}

	// The checks of the agent.
	for _, p := range []struct {
		key string
		to  *string
	}{{"adminPath", &a.AdminPath}, {"health", &a.Health}} {
		if *p.to == "" {
			*p.to = "/"
		} else {
			add(prefix("app."+p.key, validate.AppUrlPath(*p.to)))
		}
	}
	if a.HealthContains != "" {
		add(prefix("app.healthContains", validate.AppHealthText(a.HealthContains)))
	}
	if a.StartTimeout == "" {
		a.StartTimeout = DefaultStartTimeout
	} else {
		add(prefix("app.startTimeout", validate.AppStartTimeout(a.StartTimeout)))
	}
	return errors.Join(errs...)
}

func parseAppRuntime(raw json.RawMessage, what string) (AppRuntime, error) {
	var rt AppRuntime
	fields, err := object(raw, what, "runtime", "versions")
	if err != nil {
		return rt, err
	}
	var errs []error
	if v, ok := fields["runtime"]; !ok {
		errs = append(errs, fmt.Errorf("%s.runtime is necessary", what))
	} else if err := str(v, &rt.Runtime); err != nil {
		errs = append(errs, fmt.Errorf("%s.runtime: %w", what, err))
	} else {
		errs = append(errs, prefix(what+".runtime", validate.AppRuntime(rt.Runtime)))
	}
	if v, ok := fields["versions"]; !ok {
		errs = append(errs, fmt.Errorf("%s.versions is necessary", what))
	} else {
		list, err := strings_(v, what+".versions", 1, validate.MaxAppRuntimeVersions)
		errs = append(errs, err, unique(what+".versions", list))
		php := validate.IsPHPRuntime(rt.Runtime)
		for _, s := range list {
			if php {
				errs = append(errs, prefix(what+".versions", validate.PHPVersion(s)))
			} else {
				errs = append(errs, prefix(what+".versions", validate.PackImageVersion(s)))
			}
		}
		rt.Versions = list
	}
	return rt, errors.Join(errs...)
}

// parseDatabase reads one database engine of the app. The engine is a built-in engine, "none"
// or the name of a database pack.
func (a App) parseDatabase(raw json.RawMessage, what string) (AppDatabase, error) {
	db := AppDatabase{Environment: map[string]string{}}
	fields, err := object(raw, what, "engine", "environment")
	if err != nil {
		return db, err
	}
	var errs []error
	if v, ok := fields["engine"]; !ok {
		errs = append(errs, fmt.Errorf("%s.engine is necessary", what))
	} else if err := str(v, &db.Engine); err != nil {
		errs = append(errs, fmt.Errorf("%s.engine: %w", what, err))
	} else if !validate.IsAppDatabase(db.Engine) && validate.PackName(db.Engine) != nil {
		errs = append(errs, fmt.Errorf("%s.engine: use mariadb, postgresql, none or the name of a database pack, not %q", what, db.Engine))
	}
	if v, ok := fields["environment"]; ok {
		db.Environment, err = a.parseEnvironment(v, what+".environment", db.Engine != EngineNone)
		errs = append(errs, err)
	}
	return db, errors.Join(errs...)
}

func parseArchive(raw json.RawMessage, what string) (Archive, error) {
	ar := Archive{Path: ".", Strip: "0"}
	fields, err := object(raw, what, "url", "sha256", "path", "strip")
	if err != nil {
		return ar, err
	}
	var errs []error
	for _, f := range []struct {
		key      string
		to       *string
		required bool
		check    func(string) error
	}{{"url", &ar.URL, true, validate.AppArchiveURL}, {"sha256", &ar.SHA256, true, validate.SHA256}, {"path", &ar.Path, false, validate.AppDirectory}, {"strip", &ar.Strip, false, validate.AppStrip}} {
		v, ok := fields[f.key]
		if !ok {
			if f.required {
				errs = append(errs, fmt.Errorf("%s.%s is necessary", what, f.key))
			}
			continue
		}
		if err := str(v, f.to); err != nil {
			errs = append(errs, fmt.Errorf("%s.%s: %w", what, f.key, err))
			continue
		}
		errs = append(errs, prefix(what+"."+f.key, f.check(*f.to)))
	}
	return ar, errors.Join(errs...)
}

func parseCron(raw json.RawMessage, what string) (AppCron, error) {
	var job AppCron
	fields, err := object(raw, what, "schedule", "command")
	if err != nil {
		return job, err
	}
	var errs []error
	for _, f := range []struct {
		key string
		to  *string
	}{{"schedule", &job.Schedule}, {"command", &job.Command}} {
		v, ok := fields[f.key]
		if !ok {
			errs = append(errs, fmt.Errorf("%s.%s is necessary", what, f.key))
		} else if err := str(v, f.to); err != nil {
			errs = append(errs, fmt.Errorf("%s.%s: %w", what, f.key, err))
		}
	}
	if job.Schedule != "" {
		err := validate.AppCronSchedule(job.Schedule)
		if err == nil {
			// The rule does not see a range that goes down, for example "22-2". The panel
			// adds the job as a cron job of the website, and SetCronJobs refuses such a range.
			_, err = cron.Parse(job.Schedule)
		}
		errs = append(errs, prefix(what+".schedule", err))
	}
	if job.Command != "" {
		errs = append(errs, commandLine(what+".command", job.Command, true))
	}
	return job, errors.Join(errs...)
}

// parseEnvironment reads environment variables of the app and checks their placeholders. With
// database false, a database placeholder other than {database.engine} is an error.
func (a App) parseEnvironment(raw json.RawMessage, what string, database bool) (map[string]string, error) {
	var fields map[string]json.RawMessage
	if err := json.Unmarshal(raw, &fields); err != nil || fields == nil || !bytes.HasPrefix(bytes.TrimSpace(raw), []byte("{")) {
		return map[string]string{}, fmt.Errorf("%s is not a JSON object", what)
	}
	if len(fields) > validate.MaxAppEnvironment {
		return map[string]string{}, fmt.Errorf("%s can have %d variables, not %d", what, validate.MaxAppEnvironment, len(fields))
	}
	env := map[string]string{}
	var errs []error
	for name, v := range fields {
		key := what + "." + name
		var s string
		if err := str(v, &s); err != nil {
			errs = append(errs, fmt.Errorf("%s: %w", key, err))
			continue
		}
		errs = append(errs, prefix(key, validate.AppEnvName(name)), prefix(key, validate.AppEnvValue(s)))
		found := placeholderRE.FindAllStringSubmatch(s, -1)
		if len(found) > validate.MaxAppEnvPlaceholders {
			errs = append(errs, fmt.Errorf("%s has %d placeholders; the limit is %d", key, len(found), validate.MaxAppEnvPlaceholders))
		}
		for _, m := range found {
			errs = append(errs, prefix(key, a.placeholder(m[1], database)))
		}
		env[name] = s
	}
	return env, errors.Join(errs...)
}

// placeholder checks one placeholder of the environment, for example "database.host".
func (a App) placeholder(name string, database bool) error {
	switch {
	case strings.HasPrefix(name, "secret."):
		if !slices.Contains(a.Secrets, strings.TrimPrefix(name, "secret.")) {
			return fmt.Errorf("the placeholder {%s} needs the name %q in app.secrets", name, strings.TrimPrefix(name, "secret."))
		}
	case !validate.IsAppPlaceholder(name):
		return fmt.Errorf("the placeholder {%s} is not known", name)
	case (name == "locale" || name == "timezone") && !slices.Contains(a.Fields, name):
		return fmt.Errorf("the placeholder {%s} needs the field %q in app.fields", name, name)
	case strings.HasPrefix(name, "database.") && name != "database.engine" && !database:
		return fmt.Errorf("the placeholder {%s} needs a database: put it in the environment of an engine that is not none", name)
	}
	return nil
}

// commands reads a list of commands of the app, for example "build".
func commands(fields map[string]json.RawMessage, key string, maximum int) ([]string, error) {
	v, ok := fields[key]
	if !ok {
		return nil, nil
	}
	list, err := strings_(v, "app."+key, 0, maximum)
	errs := []error{err}
	for n, s := range list {
		errs = append(errs, commandLine(fmt.Sprintf("app.%s[%d]", key, n), s, true))
	}
	return list, errors.Join(errs...)
}

// errNull is the error for a JSON null. json.Unmarshal reads null as "no value", but the
// contract has no null: the publisher leaves out the key.
var errNull = errors.New("null is not a value; leave out the key")

// str reads a JSON string. Unlike json.Unmarshal, it refuses null.
func str(raw json.RawMessage, to *string) error {
	if bytes.Equal(bytes.TrimSpace(raw), []byte("null")) {
		return errNull
	}
	if !bytes.HasPrefix(bytes.TrimSpace(raw), []byte(`"`)) || json.Unmarshal(raw, to) != nil {
		return errString
	}
	return nil
}

// strings_ reads a list of minimum to maximum JSON strings.
func strings_(raw json.RawMessage, what string, minimum, maximum int) ([]string, error) {
	var items []json.RawMessage
	if !bytes.HasPrefix(bytes.TrimSpace(raw), []byte("[")) || json.Unmarshal(raw, &items) != nil {
		return nil, fmt.Errorf("%s must be a list", what)
	}
	if len(items) < minimum || len(items) > maximum {
		return nil, fmt.Errorf("%s has %d to %d values, not %d", what, minimum, maximum, len(items))
	}
	list := make([]string, 0, len(items))
	for n, item := range items {
		var s string
		if err := str(item, &s); err != nil {
			return nil, fmt.Errorf("%s[%d]: %w", what, n, err)
		}
		list = append(list, s)
	}
	return list, nil
}

// objects reads a list of minimum to maximum JSON values. The caller reads each object.
func objects(raw json.RawMessage, what string, minimum, maximum int) ([]json.RawMessage, error) {
	var items []json.RawMessage
	if !bytes.HasPrefix(bytes.TrimSpace(raw), []byte("[")) || json.Unmarshal(raw, &items) != nil {
		return nil, fmt.Errorf("%s must be a list", what)
	}
	if len(items) < minimum || len(items) > maximum {
		return nil, fmt.Errorf("%s has %d to %d values, not %d", what, minimum, maximum, len(items))
	}
	return items, nil
}

// unique refuses a value that is in a list two times.
func unique(what string, list []string) error {
	seen := map[string]bool{}
	for _, s := range list {
		if seen[s] {
			return fmt.Errorf("%s: %q is in the list two times", what, s)
		}
		seen[s] = true
	}
	return nil
}

// prefix puts the key before an error of a rule.
func prefix(key string, err error) error {
	if err == nil {
		return nil
	}
	return fmt.Errorf("%s: %w", key, err)
}
