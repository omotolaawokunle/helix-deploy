package runner

import (
	"os"
	"os/exec"
	"sync"
	"time"
)

// The protocol's limit for one output event.
const outputChunk = 32 * 1024

// pipes connects a process to its input and output.
type pipes struct {
	stdin          *os.File // Nil if there is no input.
	stdout, stderr *os.File
	childEnds      []*os.File

	reading sync.WaitGroup
	writing sync.WaitGroup
}

// attachPipes creates the pipes and gives proc its ends of them.
func attachPipes(proc *exec.Cmd, stdin []byte) (_ *pipes, err error) {
	p := &pipes{}
	defer func() {
		if err != nil {
			p.abandon()
		}
	}()

	// Without input, proc.Stdin stays nil and the process reads from /dev/null.
	if len(stdin) > 0 {
		r, w, err := os.Pipe()
		if err != nil {
			return nil, err
		}
		p.stdin, proc.Stdin = w, r
		p.childEnds = append(p.childEnds, r)
	}

	outR, outW, err := os.Pipe()
	if err != nil {
		return nil, err
	}
	p.stdout, proc.Stdout = outR, outW
	p.childEnds = append(p.childEnds, outW)

	errR, errW, err := os.Pipe()
	if err != nil {
		return nil, err
	}
	p.stderr, proc.Stderr = errR, errW
	p.childEnds = append(p.childEnds, errW)

	return p, nil
}

// copy starts moving data. Call it once the process has started, and finish after it.
func (p *pipes) copy(stdin []byte, onOutput func(Stream, []byte)) {
	// The process has its own copies. While ours are open, reading never ends.
	p.closeChildEnds()

	if p.stdin != nil {
		p.writing.Go(func() {
			// Fails when the process does not read all its input, which is up to it.
			_, _ = p.stdin.Write(stdin)
			_ = p.stdin.Close()
		})
	}

	var mu sync.Mutex // Held while calling onOutput.
	read := func(stream Stream, from *os.File) {
		buf := make([]byte, outputChunk)
		for {
			n, err := from.Read(buf)
			if n > 0 {
				mu.Lock()
				onOutput(stream, buf[:n])
				mu.Unlock()
			}
			// The end of the output, or the deadline set by finish.
			if err != nil {
				return
			}
		}
	}
	p.reading.Go(func() { read(Stdout, p.stdout) })
	p.reading.Go(func() { read(Stderr, p.stderr) })
}

// finish reads what is left for at most wait, and closes the pipes. A process left in the
// background may keep the output open for as long as it runs.
func (p *pipes) finish(wait time.Duration) {
	deadline := time.Now().Add(wait)
	// These fail only for files that do not support deadlines; pipes do.
	_ = p.stdout.SetReadDeadline(deadline)
	_ = p.stderr.SetReadDeadline(deadline)
	p.reading.Wait()

	// Ends a write that nobody is reading.
	if p.stdin != nil {
		_ = p.stdin.Close()
	}
	p.writing.Wait()

	_ = p.stdout.Close()
	_ = p.stderr.Close()
}

// abandon closes everything when the process did not start.
func (p *pipes) abandon() {
	p.closeChildEnds()
	for _, f := range []*os.File{p.stdin, p.stdout, p.stderr} {
		if f != nil {
			_ = f.Close()
		}
	}
}

func (p *pipes) closeChildEnds() {
	for _, f := range p.childEnds {
		_ = f.Close()
	}
	p.childEnds = nil
}
