package laravel

import (
	"bytes"
	"io"
	"net/url"
	"regexp"
	"slices"
	"strings"

	"github.com/calltech-app/serfex/agent/internal/hostname"
)

// An application whose setup is finished in a browser prints the address
// for it at the end of its install command. That address lets whoever
// opens it take the application over, so it does not belong in a log:
// Setup hands it to the panel and writes it to the log hidden.

// LinkSpec asks Setup for the address the commands print for finishing
// the setup in a browser.
type LinkSpec struct {
	// Hosts are the site's own names. An address on any other host is
	// neither kept nor hidden: what the commands print must not be able
	// to send the site's owner somewhere else.
	Hosts []string `json:"hosts"`
	// Prefix, when set, is what the address's path starts with
	// ("/setup"); without it any address on the site but its home page
	// counts.
	Prefix string `json:"prefix"`
}

func (s LinkSpec) validate() error {
	if len(s.Hosts) == 0 || len(s.Hosts) > 10 {
		return invalid("link needs between 1 and 10 host names of the site")
	}
	for _, h := range s.Hosts {
		if err := hostname.Validate(h); err != nil {
			return invalid("link host: %s", err.Error())
		}
	}
	if s.Prefix != "" && (!strings.HasPrefix(s.Prefix, "/") || len(s.Prefix) > 200 || strings.ContainsAny(s.Prefix, " \t\r\n\"'<>?#")) {
		return invalid("link prefix must be a path that starts with /")
	}
	return nil
}

const (
	// maxLinkLine is how much output without a line break is kept back
	// while looking for an address.
	maxLinkLine = 8 << 10
	maxLink     = 2048
)

var linkRe = regexp.MustCompile(`https?://[^\s"'<>\x00-\x1f\x7f]+`)

// linkCatcher passes a command's output on line by line, keeps the last
// address that matches spec and writes every match hidden.
type linkCatcher struct {
	w    io.Writer
	spec LinkSpec
	buf  []byte
	link string
}

func (c *linkCatcher) Write(p []byte) (int, error) {
	c.buf = append(c.buf, p...)
	for {
		i := bytes.IndexByte(c.buf, '\n')
		if i < 0 {
			break
		}
		if err := c.line(c.buf[:i+1]); err != nil {
			return 0, err
		}
		c.buf = c.buf[i+1:]
	}
	if len(c.buf) > maxLinkLine {
		// A progress bar or a dump: not worth holding back.
		if err := c.Flush(); err != nil {
			return 0, err
		}
	}
	return len(p), nil
}

// Flush writes what is left without a line break.
func (c *linkCatcher) Flush() error {
	if len(c.buf) == 0 {
		return nil
	}
	err := c.line(c.buf)
	c.buf = c.buf[:0]
	return err
}

func (c *linkCatcher) line(l []byte) error {
	out := linkRe.ReplaceAllFunc(l, func(m []byte) []byte {
		// "Open https://shop.example/setup/abc." ends a sentence.
		raw := strings.TrimRight(string(m), ".,;:!?)]}")
		hidden, ok := c.match(raw)
		if !ok {
			return m
		}
		c.link = raw
		return []byte(hidden + string(m[len(raw):]))
	})
	_, err := c.w.Write(out)
	return err
}

// match reports whether raw is an address of the site that finishes its
// setup, and how the log shows it.
func (c *linkCatcher) match(raw string) (string, bool) {
	if len(raw) > maxLink {
		return "", false
	}
	u, err := url.Parse(raw)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.User != nil {
		return "", false
	}
	if !slices.Contains(c.spec.Hosts, strings.ToLower(u.Hostname())) {
		return "", false
	}
	if c.spec.Prefix != "" {
		if !strings.HasPrefix(u.Path, c.spec.Prefix) {
			return "", false
		}
	} else if (u.Path == "" || u.Path == "/") && u.RawQuery == "" && u.Fragment == "" {
		return "", false
	}
	return u.Scheme + "://" + u.Host + "/" + redacted, true
}
