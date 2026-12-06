package main

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
	"time"
)

// statsPanel answers like the panel API for the visitor statistics of one website. The body
// of the statistics is the value of *answer.
func statsPanel(t *testing.T, answer *string) (*httptest.Server, *[]siteCall) {
	t.Helper()
	var calls []siteCall
	job := `{"id":"J1","title":"Turn on the visitor statistics of shop.example","state":"succeeded","steps":["Set visitor statistics"],"step":1}`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		call := siteCall{Method: r.Method, Path: strings.TrimPrefix(r.URL.Path, "/api/v1"), Query: r.URL.RawQuery}
		if b, _ := io.ReadAll(r.Body); len(b) > 0 {
			json.Unmarshal(b, &call.Body)
		}
		calls = append(calls, call)
		w.Header().Set("Content-Type", "application/json")
		switch key := r.Method + " " + call.Path; key {
		case "GET /websites":
			w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","status":"running","domains":[]}]}`))
		case "GET /websites/W1/visitor-stats":
			w.Write([]byte(*answer))
		case "PUT /websites/W1/visitor-stats":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"enabled":false,"job":` + job + `}`))
		case "GET /jobs/J1":
			w.Write([]byte(`{"data":` + job + `}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

const statsOn = `{"enabled":true,"allowed":true,"from":"2026-11-13","to":"2026-11-14",
"days":[{"date":"2026-11-13","requests":3329,"pageViews":730,"visitors":270,"bytes":137487700,"botRequests":263},
{"date":"2026-11-14","requests":949,"pageViews":208,"visitors":77,"bytes":39193700,"botRequests":75}],
"totals":{"requests":4278,"pageViews":938,"visitors":347,"bytes":176681400,"botRequests":338,"clientErrors":120,"serverErrors":3},
"pages":[{"name":"/","count":290},{"name":"/shop/","count":140},{"name":"/a","count":1},{"name":"/b","count":1},{"name":"/c","count":1},
{"name":"/d","count":1},{"name":"/e","count":1},{"name":"/f","count":1},{"name":"/g","count":1},{"name":"/h","count":1},{"name":"/i","count":1},{"name":"/j","count":1}],
"referrers":[{"name":"google.com","count":178}],"countries":[{"name":"GB","count":310},{"name":"unknown","count":8}],
"browsers":[{"name":"Chrome","count":488}],"bots":[{"name":"Googlebot","count":105}],
"statusCodes":[{"name":"200","count":3687},{"name":"404","count":120},{"name":"502","count":3}],
"countryAttribution":{"text":"IP geolocation by DB-IP","url":"https://db-ip.com","license":"CC BY 4.0"}}`

func TestStatsReport(t *testing.T) {
	answer := statsOn
	srv, calls := statsPanel(t, &answer)
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"stats", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	for _, s := range []string{
		"Visitor statistics of shop.example, 2026-11-13 to 2026-11-14 (UTC)",
		"Page views       938\n", "Unique visitors  347 (the sum of the unique visitors of each day)\n",
		"Requests         4,278\n", "Data sent        168.5 MiB\n", "Client errors    2.8% (4xx)\n", "Server errors    <0.1% (5xx)\n",
		"Robot requests   338 (7.9% of the requests)\n",
		"  2026-11-13         730       270     3,329     263\n",
		"Pages:\n    290  30.9%  /\n", "      1   0.1%  /h\n  and 2 more\n", "Referrers:\n    178  19.0%  google.com\n",
		"Countries:\n    310  33.0%  GB\n      8   0.9%  unknown\n", "Status codes:\n    3,687  86.2%  200\n",
		"Robots:\n    105  31.1%  Googlebot\n",
		"Country data: IP geolocation by DB-IP (https://db-ip.com, CC BY 4.0).",
	} {
		if !strings.Contains(out.String(), s) {
			t.Errorf("the report does not show %q:\n%s", s, out)
		}
	}
	if q := (*calls)[len(*calls)-1].Query; q != "" {
		t.Errorf("the default range has a query: %q", q)
	}

	// --days asks for a range that ends today (UTC).
	out.Reset()
	if err := a.dispatch(ctx, []string{"stats", "shop.example", "--days", "7"}); err != nil {
		t.Fatal(err)
	}
	today := time.Now().UTC()
	want := "from=" + today.AddDate(0, 0, -6).Format(time.DateOnly) + "&to=" + today.Format(time.DateOnly)
	if q := (*calls)[len(*calls)-1].Query; q != want {
		t.Errorf("query = %q, want %q", q, want)
	}
	for _, days := range []string{"0", "401", "-1"} {
		if err := a.dispatch(ctx, []string{"stats", "shop.example", "--days", days}); err == nil || !strings.Contains(err.Error(), "--days must be from 1 to 400") {
			t.Errorf("--days %s: %v", days, err)
		}
	}

	out.Reset()
	if err := a.dispatch(ctx, []string{"--json", "stats", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	var got visitorStats
	if err := json.Unmarshal(out.Bytes(), &got); err != nil || got.Totals.PageViews != 938 || len(got.Pages) != 12 {
		t.Errorf("--json: %v %+v", err, got)
	}
}

func TestStatsThatAreOffOrEmpty(t *testing.T) {
	answer := `{"enabled":false,"allowed":true,"from":"2026-10-16","to":"2026-11-14","days":[],"totals":{"requests":0},"countryAttribution":null}`
	srv, _ := statsPanel(t, &answer)
	a, out := testApp(srv)
	ctx := context.Background()
	for _, c := range []struct{ answer, want string }{
		{answer, "Visitor statistics are off for shop.example.\nTurn them on with: cf stats on shop.example\n"},
		{strings.Replace(answer, `"allowed":true`, `"allowed":false`, 1), "Visitor statistics are off for shop.example.\nThe plan of the website does not include visitor statistics.\n"},
		{strings.Replace(answer, `"enabled":false`, `"enabled":true`, 1), "Visitor statistics of shop.example, 2026-10-16 to 2026-11-14 (UTC)\n\nNo requests in this range. The server counts the requests from the time that the statistics are on.\n"},
	} {
		answer = c.answer
		out.Reset()
		if err := a.dispatch(ctx, []string{"stats", "shop.example"}); err != nil {
			t.Fatal(err)
		}
		if out.String() != c.want {
			t.Errorf("got:\n%s\nwant:\n%s", out, c.want)
		}
	}
}

func TestStatsOnAndOff(t *testing.T) {
	answer := statsOn
	srv, calls := statsPanel(t, &answer)
	a, out := testApp(srv)
	ctx := context.Background()
	for _, word := range []string{"on", "off"} {
		*calls = nil
		out.Reset()
		if err := a.dispatch(ctx, []string{"stats", word, "shop.example"}); err != nil {
			t.Fatal(err)
		}
		put := (*calls)[1]
		if put.Method != http.MethodPut || put.Path != "/websites/W1/visitor-stats" || !reflect.DeepEqual(put.Body, map[string]any{"enabled": word == "on"}) {
			t.Errorf("%s: %+v", word, put)
		}
		if !strings.Contains(out.String(), "Turn on the visitor statistics of shop.example") {
			t.Errorf("%s: the job is not shown:\n%s", word, out)
		}
	}
	if err := a.dispatch(ctx, []string{"stats", "on"}); err == nil || err.Error() != "give a website" {
		t.Errorf("no website: %v", err)
	}
	if !builtin["stats"] {
		t.Error("stats is a command of cf. A plugin must not replace it")
	}
}

func TestThousandsAndShare(t *testing.T) {
	for n, want := range map[int64]string{0: "0", 999: "999", 1000: "1,000", 94415: "94,415", 1234567: "1,234,567", -1234: "-1,234"} {
		if got := thousands(n); got != want {
			t.Errorf("thousands(%d) = %q, want %q", n, got, want)
		}
	}
	for _, c := range []struct {
		part, total int64
		want        string
	}{{1, 3, "33.3%"}, {0, 3, "0%"}, {1, 0, "0%"}, {1, 2000, "<0.1%"}, {3, 3, "100.0%"}} {
		if got := share(c.part, c.total); got != c.want {
			t.Errorf("share(%d, %d) = %q, want %q", c.part, c.total, got, c.want)
		}
	}
}
