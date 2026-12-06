package quadlet

import (
	"strings"
	"testing"
)

func TestPHPIni(t *testing.T) {
	if strings.Contains(PHPIni("8.5", []string{"opcache"}, nil, 0), "opcache") {
		t.Error("PHP 8.5 loads OPcache itself")
	}
	got := PHPIni("8.4", []string{"redis", "opcache"}, map[string]string{"memory_limit": "256M", "date.timezone": "Europe/London", "error_reporting": "E_ALL & ~E_DEPRECATED"}, 1<<30)
	want := "; Managed by the Cloudfactory agent. Change these values in the panel.\n" +
		"zend_extension=opcache\nextension=redis\n" +
		"date.timezone = \"Europe/London\"\nerror_reporting = E_ALL & ~E_DEPRECATED\nmemory_limit = \"256M\"\n"
	if got != want {
		t.Errorf("got:\n%s\nwant:\n%s", got, want)
	}
}

// A smaller plan can lower the memory limit of a website after the change of its php.ini. The
// file then has the memory limit, so that the website starts with no error.
func TestPHPIniKeepsTheValuesInTheMemoryLimit(t *testing.T) {
	got := PHPIni("8.4", nil, map[string]string{"memory_limit": "2G", "opcache.memory_consumption": "1024", "upload_max_filesize": "2G"}, 512<<20)
	for _, want := range []string{"memory_limit = \"536870912\"\n", "opcache.memory_consumption = \"512\"\n", "upload_max_filesize = \"2G\"\n"} {
		if !strings.Contains(got, want) {
			t.Errorf("the file does not have %q:\n%s", want, got)
		}
	}
}

// The agent checks the keys first (validate.PHPIni). The writer also leaves out a key that is
// not in the table.
func TestPHPIniWritesOnlyTheSettingsOfTheTable(t *testing.T) {
	got := PHPIni("8.4", nil, map[string]string{"auto_prepend_file": "/tmp/x.php", "memory_limit": "256M"}, 1<<30)
	if strings.Contains(got, "auto_prepend_file") {
		t.Errorf("the file has a key that is not in the table:\n%s", got)
	}
}

// The ionCube loader must be the first Zend extension: PHP stops with a fatal error when OPcache
// comes first.
func TestPHPIniLoadsIonCubeFirst(t *testing.T) {
	for _, version := range []string{"8.4", "8.5"} {
		got := PHPIni(version, []string{"zip", "opcache", "ioncube", "intl"}, nil, 1<<30)
		lines := strings.Split(got, "\n")
		if lines[1] != "zend_extension=ioncube_loader" || strings.Contains(got, "extension=ioncube\n") {
			t.Errorf("PHP %s:\n%s", version, got)
		}
	}
}
