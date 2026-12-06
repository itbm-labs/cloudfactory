package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
)

// channelList is the answer of GET /notification-channels.
type channelList struct {
	Data   []map[string]any `json:"data"`
	Scopes []struct {
		Scope  string `json:"scope"`
		Events []struct {
			Event string `json:"event"`
		} `json:"events"`
	} `json:"scopes"`
	Limit int `json:"limit"`
}

// notificationChannels: the chat and webhook channels that get the notifications
// (docs/notification-channels.md).
func (a *app) notificationChannels(ctx context.Context, args []string) error {
	sub, rest := "", []string(nil)
	if len(args) > 0 {
		sub, rest = args[0], args[1:]
	}
	switch sub {
	case "", "list", "ls":
		var r channelList
		if err := a.api.Do(ctx, http.MethodGet, "/notification-channels", nil, nil, &r); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(r.Data)
		}
		for _, c := range r.Data {
			c["enabled"] = map[bool]string{true: "on", false: "off"}[c["enabled"] == true]
		}
		a.table(r.Data, []string{"id", "scope", "type", "name", "enabled", "target", "lastSentAt", "lastError"})
		return nil
	case "add", "create":
		return a.addNotificationChannel(ctx, rest)
	case "remove", "delete":
		if err := need(rest, 1, "a channel ID (cf notifications channels list)"); err != nil {
			return err
		}
		if err := a.api.Do(ctx, http.MethodDelete, "/notification-channels/"+url.PathEscape(rest[0]), nil, nil, nil); err != nil {
			return err
		}
		fmt.Fprintln(a.out, "Removed the channel.")
		return nil
	case "test":
		if err := need(rest, 1, "a channel ID (cf notifications channels list)"); err != nil {
			return err
		}
		// A channel that does not accept the message gives an error with the reason.
		if err := a.api.Do(ctx, http.MethodPost, "/notification-channels/"+url.PathEscape(rest[0])+"/test", nil, nil, nil); err != nil {
			return fmt.Errorf("the test message failed: %w", err)
		}
		fmt.Fprintln(a.out, "The channel accepted the test message.")
		return nil
	}
	return fmt.Errorf("unknown command: notifications channels %s", sub)
}

func (a *app) addNotificationChannel(ctx context.Context, args []string) error {
	fs := flag.NewFlagSet("add", flag.ContinueOnError)
	kind := fs.String("type", "", "slack, teams, discord, telegram or webhook")
	name := fs.String("name", "", "the name of the channel, for example #alerts")
	scope := fs.String("scope", "personal", "personal (only you), account (your account) or panel (administrators)")
	events := new(multi)
	fs.Var(events, "event", "an event, for example job.failed. You can give it more than one time.")
	all := fs.Bool("all-events", false, "all the events that the scope can get")
	chatID := fs.String("chat-id", "", "Telegram: the chat ID, for example -1001234567890 or @name")
	off := fs.Bool("off", false, "add the channel, but send no message to it")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if *kind == "" || *name == "" {
		return errors.New("give --type and --name")
	}
	if *all == (len(*events) > 0) {
		return errors.New("give one or more --event, or --all-events")
	}
	selected := []string(*events)
	if *all {
		var r channelList
		if err := a.api.Do(ctx, http.MethodGet, "/notification-channels", nil, nil, &r); err != nil {
			return err
		}
		for _, s := range r.Scopes {
			if s.Scope == *scope {
				for _, e := range s.Events {
					selected = append(selected, e.Event)
				}
			}
		}
		if len(selected) == 0 {
			return fmt.Errorf("you cannot add a channel with the scope %s", *scope)
		}
	}
	body := map[string]any{"type": *kind, "name": *name, "scope": *scope, "events": selected, "enabled": !*off}
	// The address and the token are secrets: they come from the environment or the prompt.
	if *kind == "telegram" {
		if *chatID == "" {
			return errors.New("give --chat-id")
		}
		token, err := a.secret("CF_TELEGRAM_BOT_TOKEN", "Bot token: ")
		if err != nil {
			return err
		}
		body["botToken"], body["chatId"] = token, *chatID
	} else {
		u, err := a.secret("CF_CHANNEL_URL", "Webhook URL: ")
		if err != nil {
			return err
		}
		body["url"] = u
	}
	var c map[string]any
	if err := a.api.Do(ctx, http.MethodPost, "/notification-channels", nil, body, &c); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(c)
	}
	fmt.Fprintf(a.out, "Added the channel %v (%v): %v\n", c["name"], c["id"], cell(c["target"]))
	if s, ok := c["secret"].(string); ok && s != "" {
		fmt.Fprintf(a.out, "Signing secret: %s\nCopy it now. The panel does not show it again.\n", s)
	}
	fmt.Fprintf(a.out, "Send a test message: cf notifications channels test %v\n", c["id"])
	return nil
}
