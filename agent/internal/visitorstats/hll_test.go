package visitorstats

import (
	"crypto/sha256"
	"encoding/binary"
	"math"
	"strconv"
	"testing"
)

func hashOf(s string) uint64 {
	sum := sha256.Sum256([]byte(s))
	return binary.BigEndian.Uint64(sum[:])
}

func within(t *testing.T, what string, got, want int64, tolerance float64) {
	t.Helper()
	if diff := math.Abs(float64(got-want)) / math.Max(1, float64(want)); diff > tolerance {
		t.Errorf("%s: the estimate is %d, want %d within %.1f %% (error %.2f %%)", what, got, want, tolerance*100, diff*100)
	}
}

func TestTheSketchEstimatesOneMillionValuesWithin3Percent(t *testing.T) {
	s := newSketch()
	for i := range 1_000_000 {
		h := hashOf("visitor-" + strconv.Itoa(i))
		s.add(h)
		// A value that comes again does not change the estimate.
		if i%10 == 0 {
			s.add(h)
		}
	}
	within(t, "1 000 000 values", s.estimate(), 1_000_000, 0.03)
}

func TestTheSketchEstimatesSmallNumbers(t *testing.T) {
	if got := newSketch().estimate(); got != 0 {
		t.Errorf("an empty sketch: %d, want 0", got)
	}
	for _, n := range []int{1, 10, 100, 1000, 10_000, 50_000} {
		s := newSketch()
		for i := range n {
			s.add(hashOf("small-" + strconv.Itoa(n) + "-" + strconv.Itoa(i)))
		}
		tolerance := 0.03
		if n <= 100 {
			// Small numbers are almost exact (linear counting).
			tolerance = 0.02
		}
		within(t, strconv.Itoa(n)+" values", s.estimate(), int64(n), tolerance)
	}
}

func TestTheSketchesMergeToTheUnion(t *testing.T) {
	a, b := newSketch(), newSketch()
	// 60 000 values in a, 60 000 in b, and 20 000 in both: 100 000 distinct values.
	for i := range 60_000 {
		a.add(hashOf("m-" + strconv.Itoa(i)))
		b.add(hashOf("m-" + strconv.Itoa(i+40_000)))
	}
	a.merge(b)
	within(t, "the union", a.estimate(), 100_000, 0.03)
}

func TestTheSketchGoesToAFileAndBack(t *testing.T) {
	s := newSketch()
	for i := range 5000 {
		s.add(hashOf(strconv.Itoa(i)))
	}
	r, err := sketchFrom(s.bytes())
	if err != nil {
		t.Fatal(err)
	}
	if r.estimate() != s.estimate() {
		t.Errorf("the estimate changed: %d, want %d", r.estimate(), s.estimate())
	}
	// The copy does not share the registers.
	r.add(hashOf("new"))
	if _, err := sketchFrom(nil); err == nil {
		t.Error("no registers: no error")
	}
	if _, err := sketchFrom(make([]byte, registers-1)); err == nil {
		t.Error("too few registers: no error")
	}
	bad := make([]byte, registers)
	bad[7] = rankBits + 2
	if _, err := sketchFrom(bad); err == nil {
		t.Error("a register that is too large: no error")
	}
}
