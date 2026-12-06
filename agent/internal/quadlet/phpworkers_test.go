package quadlet

import (
	"strings"
	"testing"
)

func TestPHPWorkers(t *testing.T) {
	for _, c := range []struct {
		runtime    string
		workerMode bool
		workers    int
		want       []string
		not        []string
	}{
		// A website with no value gets the default of the images.
		{runtime: "frankenphp", want: []string{"CF_PHP_WORKERS=10", "CF_PHP_THREADS=10"}, not: []string{"FRANKENPHP_CONFIG"}},
		{runtime: "frankenphp", workers: 4, want: []string{"CF_PHP_WORKERS=4", "CF_PHP_THREADS=4"}},
		// The worker threads come in addition to num_threads.
		{runtime: "frankenphp", workerMode: true, workers: 4, want: []string{"CF_PHP_WORKERS=4", "CF_PHP_THREADS=1", `"FRANKENPHP_CONFIG=worker /app/public/index.php 4"`}},
		{runtime: "apache-php-fpm", workers: 1, want: []string{"CF_PHP_WORKERS=1"}, not: []string{"CF_PHP_THREADS", "FRANKENPHP_CONFIG"}},
		{runtime: "apache-php-fpm", workerMode: true, workers: 3, want: []string{"CF_PHP_WORKERS=3"}, not: []string{"CF_PHP_THREADS", "FRANKENPHP_CONFIG"}},
		{runtime: "node", workers: 3, not: []string{"CF_PHP_WORKERS", "CF_PHP_THREADS"}},
	} {
		w := website()
		w.Runtime, w.WorkerMode, w.PHPWorkers = c.runtime, c.workerMode, c.workers
		if c.runtime == "node" {
			w.Command = []string{"node", "server.js"}
		}
		u := ContainerUnit(w)
		for _, s := range c.want {
			if !strings.Contains(u, "Environment="+s+"\n") {
				t.Errorf("%+v: the unit does not contain %q:\n%s", c, s, u)
			}
		}
		for _, s := range c.not {
			if strings.Contains(u, s) {
				t.Errorf("%+v: the unit contains %q:\n%s", c, s, u)
			}
		}
	}
}
