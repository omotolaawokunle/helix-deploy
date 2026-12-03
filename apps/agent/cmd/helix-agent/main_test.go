package main

import (
	"bytes"
	"errors"
	"flag"
	"slices"
	"strings"
	"testing"
)

func TestStart(t *testing.T) {
	tests := []struct {
		args    []string
		wantErr error
		want    string // In the output.
	}{
		{[]string{"version"}, nil, "helix-agent 0."},
		{nil, errUsage, "Usage"},
		{[]string{"dance"}, errUsage, "Usage"},
		{[]string{"run", "now"}, errUsage, `unexpected argument "now"`},
		{[]string{"run", "-x"}, errUsage, "-x"},
		{[]string{"enroll", "-h"}, flag.ErrHelp, "-panel"},
	}
	for _, tt := range tests {
		var out bytes.Buffer
		if err := start(t.Context(), tt.args, &out, &out); !errors.Is(err, tt.wantErr) {
			t.Errorf("%v: %v, want %v", tt.args, err, tt.wantErr)
		}
		if !strings.Contains(out.String(), tt.want) {
			t.Errorf("%v: %q does not contain %q", tt.args, out.String(), tt.want)
		}
	}
}

func TestSplitList(t *testing.T) {
	for s, want := range map[string][]string{"": nil, " , ": nil, "deploy": {"deploy"}, "deploy, root,": {"deploy", "root"}} {
		if got := splitList(s); !slices.Equal(got, want) {
			t.Errorf("%q: %q, want %q", s, got, want)
		}
	}
}
