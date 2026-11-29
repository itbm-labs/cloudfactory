package actions

import (
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/host"
)

// A transfer gives a website and its database server to a different customer. The database
// server gets a free port of the new customer and the address of that customer. The website
// gets the database servers of the new customer, and the old customer has no record after.
func TestATransferGivesTheWebsiteAndItsDatabaseServerToTheNewCustomer(t *testing.T) {
	d, f, _ := deps(t)
	users(d)
	newFirewall(t, d)
	for _, w := range []*agentv1.Website{customerWebsite(), otherWebsite()} {
		if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: w})); err != nil {
			t.Fatal(err)
		}
	}
	if err := run(t)(d.CreateDatabase(mariaRequest(websiteID, "acme_x7k2", "acme_x7k2_shop", databaseServer("mariadb")))); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.CreateDatabase(mariaRequest(otherWebsiteID, "bolt_k3m9", "bolt_k3m9_shop", otherServer()))); err != nil {
		t.Fatal(err)
	}

	// The new customer has a MariaDB database server on port 3306, so the database server of
	// the website gets port 3307.
	moved := databaseServer("mariadb")
	moved.Customer, moved.Port = otherCustomerID, 3307
	// Without the transfer, the customer and the port of a database server do not change.
	if err := run(t)(d.SetDatabaseServer(&agentv1.DatabaseServerRequest{JobId: jobID, DatabaseServer: moved})); err == nil || !strings.Contains(err.Error(), "is a database server of the customer "+customerKey) {
		t.Errorf("a new customer with no transfer: %v", err)
	}
	// The port of a different database server of the new customer is not free.
	taken := databaseServer("mariadb")
	taken.Customer = otherCustomerID
	if err := run(t)(d.SetDatabaseServer(&agentv1.DatabaseServerRequest{JobId: jobID, DatabaseServer: taken, Transfer: true})); err == nil || !strings.Contains(err.Error(), "has the port 3306") {
		t.Errorf("a port that the new customer uses: %v", err)
	}
	f.Calls = nil
	if err := run(t)(d.SetDatabaseServer(&agentv1.DatabaseServerRequest{JobId: jobID, DatabaseServer: moved, Transfer: true})); err != nil {
		t.Fatal(err)
	}
	if customer, record, address, _ := d.State.DatabaseServer(mariaServerKey); customer != otherCustomerKey || record.Port != 3307 || address != otherAddress {
		t.Errorf("the database server is a database server of %s on %s:%d", customer, address, record.Port)
	}
	u := unitFile(t, d, host.DatabaseUser(mariaServerKey), "cf-mariadb-"+mariaServerKey+".container")
	for _, want := range []string{"PublishPort=" + otherAddress + ":3307:3306\n", "Label=io.cloudfactory.customer=" + otherCustomerKey + "\n"} {
		if !strings.Contains(u, want) {
			t.Errorf("the unit has no %q:\n%s", want, u)
		}
	}
	if !f.Called(systemctlOf(mariaServerKey) + "restart cf-mariadb-" + mariaServerKey + ".service") {
		t.Errorf("the database server did not start again: %v", f.Calls)
	}
	// The same request again changes nothing.
	f.Calls = nil
	if err := run(t)(d.SetDatabaseServer(&agentv1.DatabaseServerRequest{JobId: jobID, DatabaseServer: moved, Transfer: true})); err != nil || f.Called(systemctlOf(mariaServerKey)+"restart cf-mariadb-"+mariaServerKey+".service") {
		t.Errorf("the same transfer again: %v %v", err, f.Calls)
	}

	// Without the transfer, the website keeps its customer.
	w := customerWebsite()
	w.DatabaseInstance = otherCustomerID
	if err := run(t)(d.SetRuntime(&agentv1.WebsiteRequest{JobId: jobID2, Website: w})); err != nil {
		t.Fatal(err)
	}
	if key, _, _ := d.State.WebsiteDatabases(websiteID); key != customerKey {
		t.Errorf("a runtime change with no transfer gave the website to %q", key)
	}
	if err := run(t)(d.SetRuntime(&agentv1.WebsiteRequest{JobId: jobID2, Website: w, Transfer: true})); err != nil {
		t.Fatal(err)
	}
	if key, address, _ := d.State.WebsiteDatabases(websiteID); key != otherCustomerKey || address != otherAddress {
		t.Errorf("the website uses the database servers of %q on %s", key, address)
	}
	all, _ := d.State.DatabaseInstances()
	if _, ok := all[customerKey]; ok || len(all) != 1 {
		t.Errorf("the records after the transfer: %+v", all)
	}
	if hosts := websiteHostsFile(t, d, "acme_x7k2"); !hasDatabaseNames(hosts, otherAddress) {
		t.Errorf("the hosts file of the website does not have the address of the new customer:\n%s", hosts)
	}
	// The two websites of the new customer can connect to its two database servers, and to no
	// address of the old customer.
	access := accessFile(t, d)
	want := "add element inet cloudfactory database_access { 20001 . 169.254.80.3 . 3306, 20001 . 169.254.80.3 . 3307, 20002 . 169.254.80.3 . 3306, 20002 . 169.254.80.3 . 3307 }\n"
	if !strings.HasSuffix(access, want) {
		t.Errorf("access file:\n%s", access)
	}
}
