package visitorstats

import (
	"reflect"
	"strconv"
	"testing"
)

func TestTheTopListCountsExactlyBelowItsCapacity(t *testing.T) {
	k := newTopK(10)
	for _, name := range []string{"/", "/about", "/", "/shop", "/", "/about"} {
		k.add(name, 1)
	}
	k.add("/shop", 5)
	want := []Count{{"/shop", 6}, {"/", 3}, {"/about", 2}}
	if got := k.top(10); !reflect.DeepEqual(got, want) {
		t.Errorf("top: %v, want %v", got, want)
	}
	if got := k.top(2); !reflect.DeepEqual(got, want[:2]) {
		t.Errorf("top 2: %v, want %v", got, want[:2])
	}
}

func TestTheTopListKeepsTheFrequentValuesOfALongStream(t *testing.T) {
	k := newTopK(100)
	// 20 pages with 1000 views each, mixed with 20 000 pages with one view each. Each value
	// that comes more than total/capacity = 400 times must be in the list.
	for i := range 20_000 {
		k.add("/once/"+strconv.Itoa(i), 1)
		k.add("/frequent/"+strconv.Itoa(i%20), 1)
	}
	top := k.top(20)
	seen := map[string]bool{}
	for _, c := range top {
		seen[c.Name] = true
		// A count is never too small.
		if c.Count < 1000 {
			t.Errorf("%s: %d, want at least 1000", c.Name, c.Count)
		}
	}
	for i := range 20 {
		if name := "/frequent/" + strconv.Itoa(i); !seen[name] {
			t.Errorf("%s (1000 views) is not in the top 20: %v", name, top)
		}
	}
	if len(k.index) != 100 || len(k.items) != 100 {
		t.Errorf("the list has %d and %d values, want 100", len(k.index), len(k.items))
	}
}

func TestTheTopListOrdersTheSameCountsByName(t *testing.T) {
	k := topFrom(10, []Count{{"b", 2}, {"a", 2}, {"c", 3}, {"", 9}, {"zero", 0}})
	want := []Count{{"c", 3}, {"a", 2}, {"b", 2}}
	if got := k.top(10); !reflect.DeepEqual(got, want) {
		t.Errorf("top: %v, want %v", got, want)
	}
}

func TestTheTopListKeepsOnlyValidUTF8(t *testing.T) {
	k := newTopK(10)
	k.add("/\xff/a", 1)
	k.add("/\ufffd/a", 1)
	want := []Count{{"/\ufffd/a", 2}}
	if got := k.top(10); !reflect.DeepEqual(got, want) {
		t.Errorf("top: %+v, want %+v", got, want)
	}
}
