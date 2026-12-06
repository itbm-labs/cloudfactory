package actions

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"net/http"
	"net/url"
	"slices"
	"strings"
	"time"
)

// A small signer for AWS Signature Version 4, for the requests of the root helper to the S3 API
// of a storage instance (storagebucketconfig.go). It signs in the Authorization header, as the
// AWS documentation "Authenticating Requests: Using the Authorization Header" tells. It uses
// only the standard library: the agent has no AWS SDK.

const (
	// sigV4Algorithm is the name of the signature algorithm.
	sigV4Algorithm = "AWS4-HMAC-SHA256"
	// sigV4DateFormat is the format of the header X-Amz-Date.
	sigV4DateFormat = "20060102T150405Z"
)

// sigV4Key is the key that signs a request, and the scope of the signature.
type sigV4Key struct {
	AccessKey string
	SecretKey string
	Region    string
	Service   string
}

// sigV4Hash gives the SHA-256 hash of data in lower-case hexadecimal.
func sigV4Hash(data []byte) string {
	sum := sha256.Sum256(data)
	return hex.EncodeToString(sum[:])
}

// sign adds the headers X-Amz-Date, X-Amz-Content-Sha256 and Authorization to a request.
// payloadHash is the SHA-256 hash of the body in hexadecimal. The signature covers the Host
// header and each header that the request has before the call, except Authorization. Thus
// set all headers before the call. The HTTP client can add other headers after the call,
// for example User-Agent: the signature does not cover them.
func (k sigV4Key) sign(req *http.Request, payloadHash string, now time.Time) {
	now = now.UTC()
	date := now.Format(sigV4DateFormat)
	req.Header.Del("Authorization")
	req.Header.Set("X-Amz-Date", date)
	req.Header.Set("X-Amz-Content-Sha256", payloadHash)

	headers, signed := sigV4Headers(req)
	canonical := strings.Join([]string{
		req.Method,
		sigV4Path(req.URL),
		sigV4Query(req.URL),
		headers,
		signed,
		payloadHash,
	}, "\n")
	scope := strings.Join([]string{now.Format("20060102"), k.Region, k.Service, "aws4_request"}, "/")
	toSign := strings.Join([]string{sigV4Algorithm, date, scope, sigV4Hash([]byte(canonical))}, "\n")

	key := hmacSHA256([]byte("AWS4"+k.SecretKey), now.Format("20060102"))
	key = hmacSHA256(key, k.Region)
	key = hmacSHA256(key, k.Service)
	key = hmacSHA256(key, "aws4_request")
	signature := hex.EncodeToString(hmacSHA256(key, toSign))
	req.Header.Set("Authorization", sigV4Algorithm+" Credential="+k.AccessKey+"/"+scope+",SignedHeaders="+signed+",Signature="+signature)
}

func hmacSHA256(key []byte, data string) []byte {
	h := hmac.New(sha256.New, key)
	h.Write([]byte(data))
	return h.Sum(nil)
}

// sigV4Headers gives the canonical headers and the list of the signed headers. The names are
// in lower case and in order. Each value has no spaces at its start and its end, and one
// space in place of a sequence of spaces. The values of a header are separated by commas.
func sigV4Headers(req *http.Request) (canonical, signed string) {
	values := map[string]string{"host": req.Host}
	if req.Host == "" {
		values["host"] = req.URL.Host
	}
	for name, vv := range req.Header {
		name = strings.ToLower(name)
		if name == "authorization" {
			continue
		}
		trimmed := make([]string, len(vv))
		for i, v := range vv {
			trimmed[i] = strings.Join(strings.Fields(v), " ")
		}
		values[name] = strings.Join(trimmed, ",")
	}
	names := make([]string, 0, len(values))
	for name := range values {
		names = append(names, name)
	}
	slices.Sort(names)
	var b strings.Builder
	for _, name := range names {
		b.WriteString(name + ":" + values[name] + "\n")
	}
	return b.String(), strings.Join(names, ";")
}

// sigV4Path gives the canonical URI: the path with each byte encoded once, except the
// unreserved characters and "/". S3 does not clean the path.
func sigV4Path(u *url.URL) string {
	if u.Path == "" {
		return "/"
	}
	return sigV4Encode(u.Path, false)
}

// sigV4Query gives the canonical query string: the parameters in the order of their names,
// then of their values, with each name and each value encoded. A parameter with no value
// gets "=", for example "cors=".
func sigV4Query(u *url.URL) string {
	query, _ := url.ParseQuery(u.RawQuery)
	var pairs [][2]string
	for name, values := range query {
		for _, v := range values {
			pairs = append(pairs, [2]string{sigV4Encode(name, true), sigV4Encode(v, true)})
		}
	}
	slices.SortFunc(pairs, func(a, b [2]string) int {
		if c := strings.Compare(a[0], b[0]); c != 0 {
			return c
		}
		return strings.Compare(a[1], b[1])
	})
	out := make([]string, len(pairs))
	for i, p := range pairs {
		out[i] = p[0] + "=" + p[1]
	}
	return strings.Join(out, "&")
}

// sigV4Encode encodes each byte of s as %XX, except the unreserved characters A-Z, a-z, 0-9,
// "-", ".", "_" and "~". With slash false, "/" also stays.
func sigV4Encode(s string, slash bool) string {
	const hexDigits = "0123456789ABCDEF"
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		c := s[i]
		switch {
		case 'A' <= c && c <= 'Z', 'a' <= c && c <= 'z', '0' <= c && c <= '9', c == '-', c == '.', c == '_', c == '~':
			b.WriteByte(c)
		case c == '/' && !slash:
			b.WriteByte(c)
		default:
			b.WriteByte('%')
			b.WriteByte(hexDigits[c>>4])
			b.WriteByte(hexDigits[c&0x0f])
		}
	}
	return b.String()
}
