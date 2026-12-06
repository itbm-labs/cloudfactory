package visitorstats

import (
	"cmp"
	"container/heap"
	"slices"
	"strings"
)

// Count is a name and its count in a list of the top values, for example a path and its page
// views.
type Count struct {
	Name  string `json:"name"`
	Count int64  `json:"count"`
}

// The sizes of the lists of the top values.
const (
	// topCapacity is the number of values that a list counts for the current day.
	topCapacity = 1000
	// topKept is the number of values that a closed day keeps, and that a result gives.
	topKept = 100
)

// topK counts the most frequent values of a stream with the space-saving algorithm (Metwally,
// Agrawal and El Abbadi, 2005). It counts at most capacity values. A new value takes the place
// of the value with the smallest count, and gets that count plus one. Thus a count can be too
// large by at most the count that it replaced (err), and each value that occurs more than
// total/capacity times is in the list.
type topK struct {
	capacity int
	index    map[string]*topItem
	items    topHeap
}

type topItem struct {
	name       string
	count, err int64
	pos        int
}

func newTopK(capacity int) *topK {
	return &topK{capacity: capacity, index: map[string]*topItem{}}
}

// add counts n occurrences of a value. A name that is not valid UTF-8 gets U+FFFD in place of
// the bad bytes, because a protobuf string must be valid UTF-8.
func (t *topK) add(name string, n int64) {
	name = strings.ToValidUTF8(name, "\uFFFD")
	if it := t.index[name]; it != nil {
		it.count += n
		heap.Fix(&t.items, it.pos)
		return
	}
	if len(t.items) < t.capacity {
		it := &topItem{name: name, count: n}
		t.index[name] = it
		heap.Push(&t.items, it)
		return
	}
	// The value with the smallest count is at the root of the heap.
	it := t.items[0]
	delete(t.index, it.name)
	it.name, it.err, it.count = name, it.count, it.count+n
	t.index[name] = it
	heap.Fix(&t.items, 0)
}

// top gives the n values with the largest counts, the largest first. Values with the same count
// are in the order of their names, so that the result does not change from one call to the next.
func (t *topK) top(n int) []Count {
	out := make([]Count, 0, len(t.items))
	for _, it := range t.items {
		out = append(out, Count{Name: it.name, Count: it.count})
	}
	sortCounts(out)
	if len(out) > n {
		out = out[:n]
	}
	return out
}

// topFrom makes a list from the counts of a file.
func topFrom(capacity int, counts []Count) *topK {
	t := newTopK(capacity)
	for _, c := range counts {
		if c.Name != "" && c.Count > 0 {
			t.add(c.Name, c.Count)
		}
	}
	return t
}

func sortCounts(c []Count) {
	slices.SortFunc(c, func(a, b Count) int {
		if a.Count != b.Count {
			return cmp.Compare(b.Count, a.Count)
		}
		return cmp.Compare(a.Name, b.Name)
	})
}

// topHeap is a min-heap of the items by count.
type topHeap []*topItem

func (h topHeap) Len() int           { return len(h) }
func (h topHeap) Less(i, j int) bool { return h[i].count < h[j].count }
func (h topHeap) Swap(i, j int) {
	h[i], h[j] = h[j], h[i]
	h[i].pos, h[j].pos = i, j
}
func (h *topHeap) Push(x any) {
	it := x.(*topItem)
	it.pos = len(*h)
	*h = append(*h, it)
}
func (h *topHeap) Pop() any {
	old := *h
	it := old[len(old)-1]
	*h = old[:len(old)-1]
	return it
}
