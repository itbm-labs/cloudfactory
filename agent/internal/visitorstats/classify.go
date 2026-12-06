package visitorstats

import (
	"net/url"
	"path"
	"strings"
	"unicode/utf8"
)

// The families of browsers. A user agent that is not a bot and not one of these is "Other".
const (
	BrowserChrome  = "Chrome"
	BrowserEdge    = "Edge"
	BrowserFirefox = "Firefox"
	BrowserOpera   = "Opera"
	BrowserSafari  = "Safari"
	BrowserSamsung = "Samsung Internet"
	BrowserOther   = "Other"
)

// browser gives the family of a browser from its user agent. The order of the checks is
// important: Edge, Opera and Samsung Internet also send "Chrome" and "Safari", and Chrome also
// sends "Safari".
func browser(ua string) string {
	switch {
	case containsAny(ua, "Edg/", "Edge/", "EdgA/", "EdgiOS/"):
		return BrowserEdge
	case containsAny(ua, "OPR/", "Opera", "OPX/", "OPT/"):
		return BrowserOpera
	case strings.Contains(ua, "SamsungBrowser/"):
		return BrowserSamsung
	case containsAny(ua, "Firefox/", "FxiOS/"):
		return BrowserFirefox
	case containsAny(ua, "Chrome/", "CriOS/", "Chromium/"):
		return BrowserChrome
	case strings.Contains(ua, "Safari/") && strings.Contains(ua, "Version/"):
		return BrowserSafari
	}
	return BrowserOther
}

func containsAny(s string, subs ...string) bool {
	for _, sub := range subs {
		if strings.Contains(s, sub) {
			return true
		}
	}
	return false
}

// knownBots are the names of usual robots and tools, by a part of their user agent in lower
// case. A user agent with one of the words of botWords is also a robot.
var knownBots = []struct{ match, name string }{
	{"googlebot", "Googlebot"},
	{"google-inspectiontool", "Googlebot"},
	{"adsbot-google", "Googlebot"},
	{"bingbot", "Bingbot"},
	{"yandex", "YandexBot"},
	{"baiduspider", "Baiduspider"},
	{"duckduckbot", "DuckDuckBot"},
	{"applebot", "Applebot"},
	{"slurp", "Yahoo Slurp"},
	{"facebookexternalhit", "Facebook"},
	{"meta-externalagent", "Facebook"},
	{"twitterbot", "Twitterbot"},
	{"linkedinbot", "LinkedInBot"},
	{"gptbot", "GPTBot"},
	{"chatgpt-user", "ChatGPT"},
	{"claudebot", "ClaudeBot"},
	{"claude-user", "ClaudeBot"},
	{"perplexitybot", "PerplexityBot"},
	{"ccbot", "CCBot"},
	{"bytespider", "Bytespider"},
	{"ahrefsbot", "AhrefsBot"},
	{"semrushbot", "SemrushBot"},
	{"mj12bot", "MJ12bot"},
	{"dotbot", "DotBot"},
	{"petalbot", "PetalBot"},
	{"uptimerobot", "UptimeRobot"},
	{"pingdom", "Pingdom"},
	{"statuscake", "StatusCake"},
	{"cloudfactory", "Cloudfactory"},
	{"headlesschrome", "Headless Chrome"},
	{"phantomjs", "PhantomJS"},
	{"curl/", "curl"},
	{"wget/", "Wget"},
	{"python-requests", "python-requests"},
	{"python-urllib", "Python"},
	{"aiohttp", "Python"},
	{"httpx", "Python"},
	{"go-http-client", "Go"},
	{"okhttp", "OkHttp"},
	{"java/", "Java"},
	{"apache-httpclient", "Java"},
	{"libwww-perl", "Perl"},
	{"guzzlehttp", "PHP"},
	{"wordpress/", "WordPress"},
	{"node-fetch", "Node.js"},
	{"axios/", "Node.js"},
	{"postmanruntime", "Postman"},
	{"scrapy", "Scrapy"},
}

// botWords are words that only the user agent of a robot has.
var botWords = []string{"bot", "crawl", "spider", "slurp", "scan", "monitor", "check", "fetch", "preview", "http-client", "headless"}

// NoUserAgent is the name of the robots that send no user agent.
const NoUserAgent = "No user agent"

// bot gives the name of the robot of a user agent, or "" for a person. The name is short: the
// agent never keeps the full user agent.
func bot(ua string) string {
	if strings.TrimSpace(ua) == "" {
		return NoUserAgent
	}
	lower := asciiLower(ua)
	for _, b := range knownBots {
		if strings.Contains(lower, b.match) {
			return b.name
		}
	}
	// Cubot is a brand of phones, not a robot.
	words := strings.ReplaceAll(lower, "cubot", "cu___")
	for _, w := range botWords {
		if i := strings.Index(words, w); i >= 0 {
			return productAt(ua, i)
		}
	}
	// A browser sends "Mozilla/5.0". Most tools send only their own name.
	if !strings.HasPrefix(ua, "Mozilla/") && !strings.HasPrefix(ua, "Opera/") {
		return productAt(ua, 0)
	}
	return ""
}

// asciiLower changes only the letters A to Z to lower case. Unlike strings.ToLower, it does not
// change the length of the text, so a position in the result is the same position in the text.
func asciiLower(s string) string {
	b := []byte(s)
	for i, c := range b {
		if c >= 'A' && c <= 'Z' {
			b[i] = c + 'a' - 'A'
		}
	}
	return string(b)
}

// maxBotName is the largest name of a robot, in bytes.
const maxBotName = 40

// productAt gives the product token of a user agent around the position i, for example
// "ExampleBot" from "Mozilla/5.0 (compatible; ExampleBot/2.1; +https://example.com/bot)".
func productAt(ua string, i int) string {
	isName := func(r byte) bool {
		return r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || r == '-' || r == '_' || r == '.'
	}
	i = min(max(i, 0), len(ua))
	start, end := i, i
	for start > 0 && isName(ua[start-1]) {
		start--
	}
	for end < len(ua) && isName(ua[end]) {
		end++
	}
	name := strings.Trim(ua[start:end], ".-_")
	if name == "" {
		return "Other robot"
	}
	if len(name) > maxBotName {
		name = name[:maxBotName]
	}
	return name
}

// assetExtensions are the extensions of the files that a page loads. A request for one of
// them is not a page view.
var assetExtensions = map[string]bool{
	".css": true, ".js": true, ".mjs": true, ".map": true, ".json": true, ".xml": true, ".txt": true,
	".png": true, ".jpg": true, ".jpeg": true, ".gif": true, ".webp": true, ".avif": true, ".svg": true, ".ico": true, ".bmp": true, ".tif": true, ".tiff": true,
	".woff": true, ".woff2": true, ".ttf": true, ".otf": true, ".eot": true,
	".mp4": true, ".webm": true, ".mp3": true, ".ogg": true, ".wav": true, ".m4a": true,
	".pdf": true, ".zip": true, ".gz": true, ".tar": true, ".rar": true, ".7z": true,
	".webmanifest": true, ".wasm": true,
}

// isAsset reports whether a path is a file that a page loads, by its extension.
func isAsset(p string) bool {
	return assetExtensions[strings.ToLower(path.Ext(p))]
}

// maxPath is the largest path that a list keeps, in bytes.
const maxPath = 512

// pagePath gives the path of a request with no query string and no fragment. The path stays
// encoded, as the request sent it.
func pagePath(uri string) string {
	p, _, _ := strings.Cut(uri, "?")
	p, _, _ = strings.Cut(p, "#")
	if p == "" || p[0] != '/' {
		// An absolute form or the form of CONNECT: keep only the path. A decoded path can have
		// bytes that are not UTF-8, for example from "%ff".
		if u, err := url.Parse(p); err == nil && u.Path != "" {
			p = u.EscapedPath()
		} else {
			p = "/"
		}
	}
	return cutUTF8(p, maxPath)
}

// cutUTF8 cuts a text to at most n bytes, at the start of a character.
func cutUTF8(s string, n int) string {
	if len(s) <= n {
		return s
	}
	for n > 0 && !utf8.RuneStart(s[n]) {
		n--
	}
	return s[:n]
}

// referrerHost gives the host of a Referer header, in lower case and with no "www.", or "" when
// the referrer is not an HTTP address or is the website itself (selfHost).
func referrerHost(referer, selfHost string) string {
	if referer == "" {
		return ""
	}
	u, err := url.Parse(referer)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") {
		return ""
	}
	h := siteHost(u.Hostname())
	if h == "" || h == siteHost(selfHost) {
		return ""
	}
	return cutUTF8(h, 255)
}

// siteHost gives a host in lower case, with no port, no final dot and no "www.". The host can
// be an IPv6 address, with or without brackets.
func siteHost(h string) string {
	switch {
	case strings.HasPrefix(h, "["):
		h, _, _ = strings.Cut(h[1:], "]")
	case strings.Count(h, ":") == 1:
		h, _, _ = strings.Cut(h, ":")
	}
	h = strings.TrimSuffix(strings.ToLower(h), ".")
	return strings.TrimPrefix(h, "www.")
}
