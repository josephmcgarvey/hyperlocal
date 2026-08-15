package relayproto

import (
	"crypto/rand"
	"encoding/binary"
	"errors"
	"net"
)

// A deliberately small slice of RFC 5389: Binding Request and Binding Success
// Response with an XOR-MAPPED-ADDRESS. That is the whole of what "what do I
// look like from out there?" requires, and implementing it here means the
// hyperlocal does not depend on a third party's STUN server being reachable.

const (
	stunBindingRequest uint16 = 0x0001
	stunBindingSuccess uint16 = 0x0101
	stunMagicCookie    uint32 = 0x2112A442
	stunHeaderLen             = 20
	attrXorMappedAddr  uint16 = 0x0020
	stunFamilyIPv4     byte   = 0x01
	stunFamilyIPv6     byte   = 0x02
)

// ErrNotStun means the datagram is not a STUN message.
var ErrNotStun = errors.New("not a STUN message")

// IsStun reports whether a datagram looks like STUN.
//
// The magic cookie is what lets STUN and the relay protocol share one port
// without ambiguity: no relay frame can begin with it.
func IsStun(frame []byte) bool {
	if len(frame) < stunHeaderLen {
		return false
	}

	// The two most significant bits of a STUN message are always zero.
	if frame[0]&0xC0 != 0 {
		return false
	}

	return binary.BigEndian.Uint32(frame[4:8]) == stunMagicCookie
}

// NewBindingRequest builds a Binding Request with a fresh transaction ID.
func NewBindingRequest() ([]byte, error) {
	frame := make([]byte, stunHeaderLen)

	binary.BigEndian.PutUint16(frame[0:2], stunBindingRequest)
	binary.BigEndian.PutUint16(frame[2:4], 0)
	binary.BigEndian.PutUint32(frame[4:8], stunMagicCookie)

	if _, err := rand.Read(frame[8:stunHeaderLen]); err != nil {
		return nil, err
	}

	return frame, nil
}

// BindingResponse builds a success response reporting the observed address.
func BindingResponse(request []byte, observed *net.UDPAddr) ([]byte, error) {
	if !IsStun(request) || binary.BigEndian.Uint16(request[0:2]) != stunBindingRequest {
		return nil, ErrNotStun
	}

	attribute := encodeXorMappedAddress(observed)

	frame := make([]byte, stunHeaderLen, stunHeaderLen+len(attribute))

	binary.BigEndian.PutUint16(frame[0:2], stunBindingSuccess)
	binary.BigEndian.PutUint16(frame[2:4], uint16(len(attribute)))
	binary.BigEndian.PutUint32(frame[4:8], stunMagicCookie)
	copy(frame[8:stunHeaderLen], request[8:stunHeaderLen])

	return append(frame, attribute...), nil
}

// ParseBindingResponse extracts the mapped address from a success response.
func ParseBindingResponse(frame []byte) (*net.UDPAddr, error) {
	if !IsStun(frame) || binary.BigEndian.Uint16(frame[0:2]) != stunBindingSuccess {
		return nil, ErrNotStun
	}

	body := frame[stunHeaderLen:]

	for len(body) >= 4 {
		attrType := binary.BigEndian.Uint16(body[0:2])
		attrLen := int(binary.BigEndian.Uint16(body[2:4]))

		if len(body) < 4+attrLen {
			return nil, ErrShortFrame
		}

		if attrType == attrXorMappedAddr {
			return decodeXorMappedAddress(body[4 : 4+attrLen])
		}

		// Attributes are padded to a four-byte boundary.
		advance := 4 + attrLen
		if pad := attrLen % 4; pad != 0 {
			advance += 4 - pad
		}

		if advance > len(body) {
			break
		}

		body = body[advance:]
	}

	return nil, errors.New("STUN response carried no mapped address")
}

// encodeXorMappedAddress renders the address XORed with the magic cookie.
//
// The XOR exists because some NATs rewrite anything that looks like an IP
// address in a payload; obscuring it stops them corrupting the answer.
func encodeXorMappedAddress(addr *net.UDPAddr) []byte {
	cookie := make([]byte, 4)
	binary.BigEndian.PutUint32(cookie, stunMagicCookie)

	ipv4 := addr.IP.To4()
	family := stunFamilyIPv6
	ip := addr.IP.To16()

	if ipv4 != nil {
		family = stunFamilyIPv4
		ip = ipv4
	}

	value := make([]byte, 0, 4+len(ip))
	value = append(value, 0, family)

	port := make([]byte, 2)
	binary.BigEndian.PutUint16(port, uint16(addr.Port))
	value = append(value, port[0]^cookie[0], port[1]^cookie[1])

	for i, b := range ip {
		value = append(value, b^cookie[i%4])
	}

	attribute := make([]byte, 4, 4+len(value))
	binary.BigEndian.PutUint16(attribute[0:2], attrXorMappedAddr)
	binary.BigEndian.PutUint16(attribute[2:4], uint16(len(value)))

	return append(attribute, value...)
}

func decodeXorMappedAddress(value []byte) (*net.UDPAddr, error) {
	if len(value) < 8 {
		return nil, ErrShortFrame
	}

	cookie := make([]byte, 4)
	binary.BigEndian.PutUint32(cookie, stunMagicCookie)

	port := int(binary.BigEndian.Uint16([]byte{value[2] ^ cookie[0], value[3] ^ cookie[1]}))

	raw := value[4:]
	ip := make(net.IP, len(raw))

	for i, b := range raw {
		ip[i] = b ^ cookie[i%4]
	}

	switch value[1] {
	case stunFamilyIPv4:
		if len(ip) != 4 {
			return nil, ErrShortFrame
		}
	case stunFamilyIPv6:
		if len(ip) != 16 {
			return nil, ErrShortFrame
		}
	default:
		return nil, errors.New("unknown STUN address family")
	}

	return &net.UDPAddr{IP: ip, Port: port}, nil
}
