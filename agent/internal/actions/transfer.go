package actions

import (
	"fmt"
	"slices"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
)

// A transfer gives a website and its database servers to a different customer (SetRuntime and
// SetDatabaseServer with transfer). The records of the customers are in instances.go.

// MoveDatabases is UseDatabases for a website that goes to a different customer (a transfer,
// SetRuntime with transfer). The website leaves the record of its old customer, and the record
// of a customer with no website and no database server goes. It gives the address of the new
// customer.
func (s *State) MoveDatabases(key, websiteID string) (string, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return "", err
	}
	changed := f.Databases[key] == nil
	inst, err := f.record(key)
	if err != nil {
		return "", err
	}
	for other, old := range f.Databases {
		if other != key && slices.Contains(old.Websites, websiteID) {
			old.Websites = slices.DeleteFunc(old.Websites, func(id string) bool { return id == websiteID })
			f.forget(other)
			changed = true
		}
	}
	if !slices.Contains(inst.Websites, websiteID) {
		inst.Websites, changed = append(inst.Websites, websiteID), true
	}
	if changed {
		if err := s.write(f); err != nil {
			return "", err
		}
	}
	return quadlet.DatabaseAddress(inst.Number)
}

// MoveDatabaseServer gives a database server to a different customer (a transfer,
// SetDatabaseServer with transfer). The database server gets the port of the request on the
// address of the new customer: the panel gives a port that the new customer does not use. The
// record of a customer with no website and no database server goes. It reports true when the
// record changed. It does nothing when the state does not have the database server.
func (s *State) MoveDatabaseServer(customer, key string, port int) (bool, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return false, err
	}
	from, old := "", (*DatabaseServer)(nil)
	for other, inst := range f.Databases {
		if srv := inst.Servers[key]; srv != nil {
			from, old = other, srv
		}
	}
	if old == nil || (from == customer && old.Port == port) {
		return false, nil
	}
	inst, err := f.record(customer)
	if err != nil {
		return false, err
	}
	for other, srv := range inst.Servers {
		if other != key && srv.Port == port {
			return false, fmt.Errorf("the database server %s of the customer has the port %d", other, port)
		}
	}
	moved := *old
	moved.Port = port
	delete(f.Databases[from].Servers, key)
	if inst.Servers == nil {
		inst.Servers = map[string]*DatabaseServer{}
	}
	inst.Servers[key] = &moved
	f.forget(from)
	return true, s.write(f)
}

// moveDatabases is State.MoveDatabases. It holds dbMu, as each change of the records does.
func (d *Deps) moveDatabases(key, websiteID string) error {
	d.dbMu.Lock()
	defer d.dbMu.Unlock()
	_, err := d.State.MoveDatabases(key, websiteID)
	return err
}

// transferServer gives a database server of this server to the customer of the request, with
// the port of the request (State.MoveDatabaseServer). The next start writes the unit again,
// so the container publishes its port on the address of the new customer.
func (d *Deps) transferServer(s *agentv1.DatabaseServer) error {
	key, err := serverKey(s.GetId())
	if err != nil {
		return err
	}
	customer, err := instanceKey(s.GetCustomer())
	if err != nil {
		return err
	}
	lock := d.instanceLock(key)
	lock.Lock()
	defer lock.Unlock()
	d.dbMu.Lock()
	defer d.dbMu.Unlock()
	changed, err := d.State.MoveDatabaseServer(customer, key, int(s.GetPort()))
	if changed {
		delete(d.dbReady, dbServer{ID: key, Engine: s.GetEngine()})
	}
	return err
}
