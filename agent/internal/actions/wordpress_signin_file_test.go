package actions

import (
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

// runWriteSignInPlugin runs the script that writes the must-use plugin with the real shell, in
// a document root in a temporary directory.
func runWriteSignInPlugin(t *testing.T, root string) error {
	t.Helper()
	cmd := exec.Command("sh", "-c", writeSignInPlugin, "sh", filepath.Join(root, "wp-content", "mu-plugins"))
	cmd.Stdin = strings.NewReader(signInPlugin)
	return cmd.Run()
}

// The agent writes the plugin, and replaces only its own plugin, never a different file with
// the same name.
func TestWriteSignInPluginReplacesOnlyItsOwnFile(t *testing.T) {
	if !strings.Contains(signInPlugin, signInPluginMark) {
		t.Fatalf("the plugin does not have the line %q", signInPluginMark)
	}
	root := t.TempDir()
	if err := os.MkdirAll(filepath.Join(root, "wp-content"), 0o755); err != nil {
		t.Fatal(err)
	}
	file := filepath.Join(root, "wp-content", "mu-plugins", signInPluginName)

	// No plugin: the agent makes mu-plugins and writes the plugin. Then it writes it again.
	for range 2 {
		if err := runWriteSignInPlugin(t, root); err != nil {
			t.Fatal(err)
		}
		if b, _ := os.ReadFile(file); string(b) != signInPlugin {
			t.Fatal("the agent did not write the plugin")
		}
	}

	// A different plugin with the same name stays.
	other := "<?php\n/* Plugin Name: Something else */\n"
	if err := os.WriteFile(file, []byte(other), 0o644); err != nil {
		t.Fatal(err)
	}
	err := runWriteSignInPlugin(t, root)
	if err == nil || !strings.Contains(err.Error(), "exit status 5") {
		t.Fatalf("got %v, want exit status 5", err)
	}
	if b, _ := os.ReadFile(file); string(b) != other {
		t.Error("the agent replaced a different plugin")
	}

	// A directory with the name of the plugin stays.
	if err := os.Remove(file); err != nil {
		t.Fatal(err)
	}
	if err := os.Mkdir(file, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := runWriteSignInPlugin(t, root); err == nil || !strings.Contains(err.Error(), "exit status 5") {
		t.Fatalf("got %v, want exit status 5", err)
	}
}
