package quadlet

import (
	"fmt"
	"maps"
	"slices"
	"strings"

	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// IonCube is the plan extension of the ionCube loader. The file loads it as a Zend extension.
const IonCube = "ioncube"

// PHPIni gives the php.ini file for a website: the extensions and the values of the plan.
// The caller must check the keys and values with validate.PHPIni first. A value of a setting
// that cannot be more than the memory limit of the website gets the memory limit in its place,
// because a smaller plan can lower the memory limit after the value was set.
// From PHP 8.5, OPcache is always part of PHP, so the file does not load it.
func PHPIni(phpVersion string, extensions []string, values map[string]string, memoryBytes int64) string {
	var b strings.Builder
	b.WriteString("; Managed by the Cloudfactory agent. Change these values in the panel.\n")
	builtinOpcache := phpAtLeast(phpVersion, 8, 5)
	// The ionCube loader must be the first Zend extension, before OPcache. Only the Apache and
	// PHP-FPM image has it (images/apache-php-fpm/Containerfile).
	if slices.Contains(extensions, IonCube) {
		b.WriteString("zend_extension=ioncube_loader\n")
	}
	for _, ext := range slices.Sorted(slices.Values(extensions)) {
		if ext == IonCube {
			continue
		}
		if ext == "opcache" {
			if !builtinOpcache {
				b.WriteString("zend_extension=opcache\n")
			}
			continue
		}
		fmt.Fprintf(&b, "extension=%s\n", ext)
	}
	for _, k := range slices.Sorted(maps.Keys(values)) {
		s, ok := validate.PHPIniSetting(k)
		if !ok {
			continue
		}
		v := s.Limit(values[k], memoryBytes)
		if s.Bare {
			// A PHP constant expression from the table, for example E_ALL & ~E_DEPRECATED.
			// PHP reads a value in quotes as text.
			fmt.Fprintf(&b, "%s = %s\n", k, v)
			continue
		}
		fmt.Fprintf(&b, "%s = \"%s\"\n", k, v)
	}
	return b.String()
}
