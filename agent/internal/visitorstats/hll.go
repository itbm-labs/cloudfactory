package visitorstats

import (
	"errors"
	"math"
	"math/bits"
)

// precision is the number of bits of a hash that select a register of a sketch. 2^14 registers
// give a standard error of about 0.8 %, with 16 KiB for each website.
const precision = 14

const (
	registers = 1 << precision
	// rankBits is the number of bits of a hash after the bits of the register.
	rankBits = 64 - precision
)

// sketch is a HyperLogLog: an estimate of the number of distinct values, from the hashes of
// the values. Each register keeps the largest rank (the position of the first 1 bit) of the
// hashes that select it. The agent keeps the registers only for the current day: a closed day
// keeps the estimate only.
type sketch struct {
	reg []byte
}

func newSketch() *sketch { return &sketch{reg: make([]byte, registers)} }

// add counts a hash. The hash must be uniform, for example from SHA-256.
func (s *sketch) add(h uint64) {
	i := h >> rankBits
	rank := byte(bits.LeadingZeros64(h<<precision|1<<(precision-1)) + 1)
	if rank > s.reg[i] {
		s.reg[i] = rank
	}
}

// merge adds the values of a different sketch.
func (s *sketch) merge(o *sketch) {
	for i, r := range o.reg {
		if r > s.reg[i] {
			s.reg[i] = r
		}
	}
}

// bytes gives the registers, for a file.
func (s *sketch) bytes() []byte { return append([]byte(nil), s.reg...) }

// sketchFrom reads the registers from a file. It refuses registers that a sketch cannot have.
func sketchFrom(b []byte) (*sketch, error) {
	if len(b) != registers {
		return nil, errors.New("the visitor sketch has the wrong size")
	}
	for _, r := range b {
		if r > rankBits+1 {
			return nil, errors.New("the visitor sketch has a register that is not valid")
		}
	}
	return &sketch{reg: append([]byte(nil), b...)}, nil
}

// estimate gives the number of distinct values. It uses the improved estimator of Otmar Ertl
// ("New cardinality estimation algorithms for HyperLogLog sketches", 2017), which needs no
// table of bias corrections and is good for small and large numbers.
func (s *sketch) estimate() int64 {
	var c [rankBits + 2]float64
	for _, r := range s.reg {
		c[r]++
	}
	m := float64(registers)
	z := m * tau(1-c[rankBits+1]/m)
	for k := rankBits; k >= 1; k-- {
		z = 0.5 * (z + c[k])
	}
	z += m * sigma(c[0]/m)
	if math.IsInf(z, 1) {
		return 0
	}
	return int64(math.Round(m * m / (2 * math.Ln2) / z))
}

func sigma(x float64) float64 {
	if x == 1 {
		return math.Inf(1)
	}
	y, z := 1.0, x
	for {
		x *= x
		prev := z
		z += x * y
		y += y
		if z == prev {
			return z
		}
	}
}

func tau(x float64) float64 {
	if x == 0 || x == 1 {
		return 0
	}
	y, z := 1.0, 1-x
	for {
		x = math.Sqrt(x)
		prev := z
		y *= 0.5
		z -= (1 - x) * (1 - x) * y
		if z == prev {
			return z / 3
		}
	}
}
