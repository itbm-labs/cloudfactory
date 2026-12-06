package quadlet

// DefaultPHPWorkers is the number of PHP workers of a PHP website with no value. The PHP images
// have the same default (images/frankenphp/Caddyfile, images/apache-php-fpm/start.sh).
const DefaultPHPWorkers = 10

// PHPWorkers gives the number of PHP workers for the value of a website. A value of 0 or less
// gives DefaultPHPWorkers.
func PHPWorkers(n int) int {
	if n <= 0 {
		return DefaultPHPWorkers
	}
	return n
}
