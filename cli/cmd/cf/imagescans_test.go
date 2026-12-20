package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// imageScanJSON is a scan of a fake panel with two of its three vulnerabilities in the list.
const imageScanJSON = `{"id":"S1","state":"done","counts":{"critical":1,"high":1,"medium":0,"low":1,"negligible":0,"unknown":0},"total":3,"fixable":2,"exploited":1,
"scannedAt":"2026-12-12T03:12:00+00:00","startedAt":"2026-12-12T03:08:00+00:00","trigger":"scheduled","digest":"sha256:1111","distro":"debian 12.8","scanner":"grype 0.104.1",
"databaseBuiltAt":"2026-12-11T06:00:00+00:00","truncated":true,"error":null,"jobId":"J1","findings":[
{"id":"CVE-2023-44487","severity":"high","package":"libnghttp2-14","version":"1.52.0-1","type":"deb","fixedIn":"1.52.0-1+deb12u1","path":"/var/lib/dpkg/status","exploited":true,"url":null,"title":null},
{"id":"CVE-2023-45853","severity":"critical","package":"zlib1g","version":"1.2.13","type":"deb","fixedIn":null,"path":"/var/lib/dpkg/status","exploited":false,"url":null,"title":null}]}`

// imageScanPanel answers like the panel API for the scans of a container image and of an image
// of the administrators. It records each change as "METHOD path".
func imageScanPanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		io.ReadAll(r.Body)
		if r.Method != http.MethodGet {
			calls = append(calls, r.Method+" "+r.URL.Path)
		}
		switch path := strings.TrimPrefix(r.URL.Path, "/api/v1"); {
		case path == "/container-images":
			w.Write([]byte(`{"data":[{"id":"I1","name":"Shop API","reference":"ghcr.io/acme/shop","tag":"1.4","digest":"sha256:1111","imageScan":{"id":"S1","state":"done"}},
				{"id":"I2","name":"Docs","reference":"ghcr.io/acme/docs","tag":"1","digest":"sha256:2222","imageScan":null}],"canAdd":true}`))
		case path == "/images":
			w.Write([]byte(`{"data":[{"id":"M1","name":"Node.js app","custom":true,"imageScan":{"id":"S1","state":"done"}}]}`))
		case path == "/image-scans/S1":
			w.Write([]byte(imageScanJSON))
		case r.Method == http.MethodPost && (path == "/container-images/I1/scan" || path == "/images/M1/scan"):
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"scan":{"id":"S1","state":"running"},"job":{"id":"J9","action":"ScanImage"}}`))
		case r.Method == http.MethodPost && path == "/container-images/I2/scan":
			w.WriteHeader(http.StatusConflict)
			w.Write([]byte(`{"message":"No website runs the current version of this image."}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	return srv, &calls
}

func TestContainerImageScan(t *testing.T) {
	srv, calls := imageScanPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"container-images", "scan", "shop api"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "The vulnerability scan of Shop API started (job J9).") || !strings.Contains(out.String(), "cf container-images vulnerabilities I1") {
		t.Errorf("output:\n%s", out)
	}
	if err := a.dispatch(ctx, []string{"container-images", "scan", "Docs"}); err == nil || !strings.Contains(err.Error(), "No website runs") {
		t.Errorf("error %v", err)
	}
	if strings.Join(*calls, "\n") != "POST /api/v1/container-images/I1/scan\nPOST /api/v1/container-images/I2/scan" {
		t.Errorf("calls %v", *calls)
	}

	out.Reset()
	if err := a.dispatch(ctx, []string{"container-images", "vulnerabilities", "Shop API"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		"Found:         critical 1, high 1, medium 0, low 1, negligible 0, unknown 0\n",
		"Exploited:     1 (known exploited)\n",
		"System:        debian 12.8\n",
		"The list has the 2 most severe of the 3 vulnerabilities.\n",
	} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in:\n%s", want, out)
		}
	}
	lines := strings.Split(out.String(), "\n")
	var found []string
	for _, l := range lines {
		if strings.HasPrefix(l, "CVE-") {
			found = append(found, row(l))
		}
	}
	if strings.Join(found, "|") != "CVE-2023-44487 high libnghttp2-14 1.52.0-1 1.52.0-1+deb12u1 yes|CVE-2023-45853 critical zlib1g 1.2.13 - no" {
		t.Errorf("rows %q", found)
	}
	if err := a.dispatch(ctx, []string{"container-images", "vulnerabilities", "Docs"}); err == nil || !strings.Contains(err.Error(), "has no vulnerability scan") {
		t.Errorf("error %v", err)
	}
}

func TestImageScan(t *testing.T) {
	srv, calls := imageScanPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"images", "scan", "M1"}); err != nil {
		t.Fatal(err)
	}
	if len(*calls) != 1 || (*calls)[0] != "POST /api/v1/images/M1/scan" {
		t.Errorf("calls %v", *calls)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"images", "vulnerabilities", "M1"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "State:         done\n") {
		t.Errorf("output:\n%s", out)
	}
	if err := a.dispatch(ctx, []string{"images", "vulnerabilities", "M2"}); err == nil || !strings.Contains(err.Error(), "there is no image M2") {
		t.Errorf("error %v", err)
	}
}
