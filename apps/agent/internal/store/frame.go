package store

import (
	"encoding/binary"
	"errors"
	"fmt"
	"hash/crc32"
	"io"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/runner"
)

// The output file is a row of frames, one for each event:
//
//	4 bytes  checksum of everything after it
//	4 bytes  length of the data
//	1 byte   stream
//	n bytes  data
//
// Numbers are big-endian. The checksum finds frames that were not completely written when
// the agent or the server stopped. Event numbers are not stored; they follow from the order.
const (
	frameHeader = 9

	// The protocol's limit for one output event.
	maxData = 32 * 1024
)

// errBadFrame means that a frame is incomplete or damaged.
var errBadFrame = errors.New("damaged output")

// In the file, a stream is its place in this list plus 1, so that zeroes are not valid.
var streams = [...]runner.Stream{runner.Stdout, runner.Stderr}

func frameSize(data []byte) int64 { return frameHeader + int64(len(data)) }

func encodeFrame(stream runner.Stream, data []byte) ([]byte, error) {
	frame := make([]byte, frameHeader, frameSize(data))
	for i, s := range streams {
		if s == stream {
			frame[8] = byte(i + 1)
		}
	}
	if frame[8] == 0 {
		return nil, fmt.Errorf("unknown stream %q", stream)
	}

	binary.BigEndian.PutUint32(frame[4:], uint32(len(data)))
	frame = append(frame, data...)
	binary.BigEndian.PutUint32(frame, crc32.ChecksumIEEE(frame[4:]))
	return frame, nil
}

// readFrame returns io.EOF at the end of r, and errBadFrame if what follows is not a
// complete frame.
func readFrame(r io.Reader) (runner.Stream, []byte, error) {
	var header [frameHeader]byte
	if _, err := io.ReadFull(r, header[:]); err != nil {
		return "", nil, incomplete(err)
	}

	length := binary.BigEndian.Uint32(header[4:])
	stream := int(header[8]) - 1
	if length > maxData || stream < 0 || stream >= len(streams) {
		return "", nil, errBadFrame
	}

	data := make([]byte, length)
	if _, err := io.ReadFull(r, data); err != nil {
		if errors.Is(err, io.EOF) {
			err = io.ErrUnexpectedEOF // The header was there, so this is not the end.
		}
		return "", nil, incomplete(err)
	}

	sum := crc32.Update(crc32.ChecksumIEEE(header[4:]), crc32.IEEETable, data)
	if sum != binary.BigEndian.Uint32(header[:]) {
		return "", nil, errBadFrame
	}
	return streams[stream], data, nil
}

func incomplete(err error) error {
	if errors.Is(err, io.ErrUnexpectedEOF) {
		return errBadFrame
	}
	return err
}
