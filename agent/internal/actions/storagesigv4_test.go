package actions

import (
	"net/http"
	"strings"
	"testing"
	"time"
)

// The examples of the AWS documentation "Signature Calculations for the Authorization Header:
// Transferring Payload in a Single Chunk (AWS Signature Version 4)", with the example key of
// the documentation.
var sigV4Example = sigV4Key{
	AccessKey: "AKIAIOSFODNN7EXAMPLE",
	SecretKey: "wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY",
	Region:    "us-east-1",
	Service:   "s3",
}

var sigV4ExampleTime = time.Date(2013, 5, 24, 0, 0, 0, 0, time.UTC)

func TestSigV4SignsTheExamplesOfTheAWSDocumentation(t *testing.T) {
	for _, c := range []struct {
		name    string
		method  string
		url     string
		headers map[string]string
		payload string
		want    string
	}{
		{
			name: "GET object", method: http.MethodGet, url: "https://examplebucket.s3.amazonaws.com/test.txt",
			headers: map[string]string{"Range": "bytes=0-9"},
			want:    "AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,SignedHeaders=host;range;x-amz-content-sha256;x-amz-date,Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41",
		},
		{
			name: "PUT object", method: http.MethodPut, url: "https://examplebucket.s3.amazonaws.com/test$file.text",
			headers: map[string]string{"Date": "Fri, 24 May 2013 00:00:00 GMT", "X-Amz-Storage-Class": "REDUCED_REDUNDANCY"},
			payload: "Welcome to Amazon S3.",
			want:    "AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,SignedHeaders=date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class,Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd",
		},
		{
			// A parameter with no value, as "cors" and "publicAccessBlock".
			name: "GET bucket lifecycle", method: http.MethodGet, url: "https://examplebucket.s3.amazonaws.com/?lifecycle",
			want: "AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,SignedHeaders=host;x-amz-content-sha256;x-amz-date,Signature=fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543",
		},
		{
			name: "GET bucket (list objects)", method: http.MethodGet, url: "https://examplebucket.s3.amazonaws.com/?max-keys=2&prefix=J",
			want: "AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,SignedHeaders=host;x-amz-content-sha256;x-amz-date,Signature=34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7",
		},
	} {
		t.Run(c.name, func(t *testing.T) {
			req, err := http.NewRequest(c.method, c.url, strings.NewReader(c.payload))
			if err != nil {
				t.Fatal(err)
			}
			for name, value := range c.headers {
				req.Header.Set(name, value)
			}
			sigV4Example.sign(req, sigV4Hash([]byte(c.payload)), sigV4ExampleTime)
			if got := req.Header.Get("Authorization"); got != c.want {
				t.Errorf("Authorization:\n got %s\nwant %s", got, c.want)
			}
			if req.Header.Get("X-Amz-Date") != "20130524T000000Z" || req.Header.Get("X-Amz-Content-Sha256") != sigV4Hash([]byte(c.payload)) {
				t.Errorf("headers: %v", req.Header)
			}
		})
	}
}

// A second signature replaces the first: the header Authorization is not signed.
func TestSigV4SignsAgain(t *testing.T) {
	req, _ := http.NewRequest(http.MethodGet, "https://examplebucket.s3.amazonaws.com/test.txt", nil)
	req.Header.Set("Range", "bytes=0-9")
	sigV4Example.sign(req, sigV4Hash(nil), sigV4ExampleTime.Add(-time.Hour))
	sigV4Example.sign(req, sigV4Hash(nil), sigV4ExampleTime)
	if got := req.Header.Get("Authorization"); !strings.HasSuffix(got, "Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41") {
		t.Errorf("Authorization: %s", got)
	}
}

func TestSigV4Encode(t *testing.T) {
	for in, want := range map[string]string{
		"/photos/a b+c.txt": "/photos/a%20b%2Bc.txt",
		"/ü~_-.":            "/%C3%BC~_-.",
	} {
		if got := sigV4Encode(in, false); got != want {
			t.Errorf("sigV4Encode(%q, false) = %q, not %q", in, got, want)
		}
	}
	if got := sigV4Encode("a/b=c", true); got != "a%2Fb%3Dc" {
		t.Errorf("a query value: %q", got)
	}
}
