package visitorstats

import "testing"

func TestBrowserFamilies(t *testing.T) {
	for ua, want := range map[string]string{
		"Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36":                                BrowserChrome,
		"Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.6778.73 Mobile/15E148 Safari/604.1": BrowserChrome,
		"Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0":                  BrowserEdge,
		"Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 OPR/115.0.0.0":                  BrowserOpera,
		"Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/27.0 Chrome/125.0.0.0 Mobile Safari/537.36":     BrowserSamsung,
		"Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0":                                                                         BrowserFirefox,
		"Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15":                          BrowserSafari,
		"Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [FBAN/FBIOS]":                     BrowserOther,
	} {
		if got := browser(ua); got != want {
			t.Errorf("%s: %s, want %s", ua, got, want)
		}
	}
}

func TestRobots(t *testing.T) {
	for ua, want := range map[string]string{
		"":    NoUserAgent,
		"   ": NoUserAgent,
		"Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)":                                      "Googlebot",
		"Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)":                                       "Bingbot",
		"Mozilla/5.0 (compatible; ExampleCrawler/1.4; +https://crawler.example.com)":                                    "ExampleCrawler",
		"Mozilla/5.0 (compatible; Yahoo! Slurp; http://help.yahoo.com/help/us/ysearch/slurp)":                           "Yahoo Slurp",
		"Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0.0.0 Safari/537.36": "Headless Chrome",
		"curl/8.5.0":                          "curl",
		"Wget/1.21.4":                         "Wget",
		"python-requests/2.32.3":              "python-requests",
		"Go-http-client/2.0":                  "Go",
		"Cloudfactory-Uptime/1":               "Cloudfactory",
		"SiteMonitor/3.0":                     "SiteMonitor",
		"SomeTool/1.0 (+https://example.com)": "SomeTool",
	} {
		if got := bot(ua); got != want {
			t.Errorf("%q: %q, want %q", ua, got, want)
		}
	}
	for _, ua := range []string{
		"Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
		"Mozilla/5.0 (Linux; Android 10; CUBOT X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36",
		"Opera/9.80 (Windows NT 6.1) Presto/2.12.388 Version/12.18",
	} {
		if got := bot(ua); got != "" {
			t.Errorf("%q is a person, not the robot %q", ua, got)
		}
	}
	long := "Mozilla/5.0 (compatible; " + "AVeryLongNameOfARobotThatGoesOnAndOnAndOnBot/1.0)"
	if got := bot(long); len(got) > maxBotName {
		t.Errorf("the name of a robot has %d bytes: %q", len(got), got)
	}
}

func TestLettersThatGetLongerInLowerCaseDoNotMoveTheName(t *testing.T) {
	// The lower case of U+023A has 3 bytes, and the letter has 2. A position in a text in lower
	// case can be after the end of the text.
	for ua, want := range map[string]string{
		"ȺȺȺȺbot":                  "bot",
		"Mozilla/5.0 (ȺȺȺȺ) bot":   "bot",
		"Mozilla/5.0 ȺȺȺȺȺbot":     "bot",
		"Mozilla/5.0 ȺȺ ScanBot/2": "ScanBot",
	} {
		if got := bot(ua); got != want {
			t.Errorf("%q: %q, want %q", ua, got, want)
		}
	}
	for _, i := range []int{-1, 0, 3, 4, 50} {
		if got := productAt("abc", i); got != "abc" {
			t.Errorf("productAt at %d: %q", i, got)
		}
	}
}

func TestPathsAndAssets(t *testing.T) {
	for uri, want := range map[string]string{
		"/":                         "/",
		"/shop?utm_source=x&id=7":   "/shop",
		"/a/b/?q=1#top":             "/a/b/",
		"":                          "/",
		"https://example.com/x?y=1": "/x",
		// The path of an absolute form stays encoded, as the path of the usual form does.
		"http://shop.example/%ff/../":   "/%ff/../",
		"http://shop.example/caf%C3%A9": "/caf%C3%A9",
	} {
		if got := pagePath(uri); got != want {
			t.Errorf("%q: %q, want %q", uri, got, want)
		}
	}
	for p, want := range map[string]bool{
		"/app.css": true, "/js/app.3f2a.js": true, "/img/logo.PNG": true, "/fonts/a.woff2": true, "/app.js.map": true, "/favicon.ico": true,
		"/": false, "/about": false, "/blog/post.html": false, "/index.php": false,
	} {
		if got := isAsset(p); got != want {
			t.Errorf("%s: %v, want %v", p, got, want)
		}
	}
	long := "/" + string(make([]byte, 2000))
	if got := pagePath(long); len(got) > maxPath {
		t.Errorf("the path has %d bytes", len(got))
	}
	if got := cutUTF8("/é", 2); got != "/" {
		t.Errorf("cutUTF8 cut a character: %q", got)
	}
}

func TestReferrerHosts(t *testing.T) {
	for _, c := range []struct{ referer, host, want string }{
		{"https://www.google.com/", "shop.example.com", "google.com"},
		{"https://news.ycombinator.com/item?id=1", "shop.example.com", "news.ycombinator.com"},
		{"https://shop.example.com/cart", "shop.example.com", ""},
		{"https://www.shop.example.com/cart", "shop.example.com:443", ""},
		{"https://SHOP.example.com./", "shop.example.com", ""},
		{"android-app://com.google.android.gm/", "shop.example.com", ""},
		{"not a url", "shop.example.com", ""},
		{"", "shop.example.com", ""},
		{"http://[2001:db8::1]:8080/x", "shop.example.com", "2001:db8::1"},
	} {
		if got := referrerHost(c.referer, c.host); got != c.want {
			t.Errorf("%q on %s: %q, want %q", c.referer, c.host, got, c.want)
		}
	}
}
