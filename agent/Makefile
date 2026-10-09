# Build the agent and relay for every supported platform.
#
#   make            build for this machine into ../bin
#   make release    build every target into ../dist
#   make test       run the suite
#   make check      fmt, vet and test — what CI would run

BIN_DIR := ../bin
DIST_DIR := ../dist
VERSION ?= $(shell git describe --tags --always --dirty 2>/dev/null || echo dev)
MODULE  := github.com/josephmcgarvey/hyperlocal-control/agent

# VERSION is stamped into the binary, not just computed. Without the -X the
# agent falls back to its compiled-in default and reports that to the control
# plane, so every build looks like the same version in the panel.
LDFLAGS := -s -w -X $(MODULE)/internal/agent.Version=$(VERSION)

# Built without cgo, so one linux/amd64 binary runs on every distribution.
#
# Only linux/amd64 is a native build on the release runner; every other target
# is a cross-compile, for which Go turns cgo off by itself. That asymmetry made
# linux/amd64 the one binary dynamically linked against the runner's glibc,
# demanding GLIBC_2.34 and refusing to start on anything older than Ubuntu
# 22.04. The stdlib packages that reach for cgo here — os/user and net — both
# have pure Go implementations that serve us fine.
#
# Not exported globally: `make check` runs the race detector, which needs cgo.
GO_BUILD := CGO_ENABLED=0 go build

# The agent runs on devices; the relay runs on a server with a public address.
AGENT_TARGETS := \
	linux/amd64 \
	linux/arm64 \
	windows/amd64 \
	windows/arm64 \
	darwin/amd64 \
	darwin/arm64

RELAY_TARGETS := \
	linux/amd64 \
	linux/arm64

.PHONY: all
all:
	@mkdir -p $(BIN_DIR)
	$(GO_BUILD) -ldflags "$(LDFLAGS)" -o $(BIN_DIR)/hyperlocal-agent ./cmd/hyperlocal-agent
	$(GO_BUILD) -ldflags "$(LDFLAGS)" -o $(BIN_DIR)/hyperlocal-relay ./cmd/hyperlocal-relay
	@echo "built $(BIN_DIR)/hyperlocal-agent and $(BIN_DIR)/hyperlocal-relay"

.PHONY: release
release:
	@# Emptied first, not just created. The release workflow uploads dist/*,
	@# so a binary left behind by an earlier build — under an old name, or for
	@# a target since dropped — would be published alongside this one.
	@rm -rf $(DIST_DIR)
	@mkdir -p $(DIST_DIR)
	@$(foreach target,$(AGENT_TARGETS), \
		os=$(word 1,$(subst /, ,$(target))); arch=$(word 2,$(subst /, ,$(target))); \
		ext=$$([ "$$os" = "windows" ] && echo .exe || echo ""); \
		echo "  agent  $$os/$$arch"; \
		GOOS=$$os GOARCH=$$arch $(GO_BUILD) -ldflags "$(LDFLAGS)" \
			-o $(DIST_DIR)/hyperlocal-agent-$$os-$$arch$$ext ./cmd/hyperlocal-agent || exit 1; \
	)
	@$(foreach target,$(RELAY_TARGETS), \
		os=$(word 1,$(subst /, ,$(target))); arch=$(word 2,$(subst /, ,$(target))); \
		echo "  relay  $$os/$$arch"; \
		GOOS=$$os GOARCH=$$arch $(GO_BUILD) -ldflags "$(LDFLAGS)" \
			-o $(DIST_DIR)/hyperlocal-relay-$$os-$$arch ./cmd/hyperlocal-relay || exit 1; \
	)
	@echo "release binaries in $(DIST_DIR)"

.PHONY: test
test:
	go test ./...

.PHONY: check
check:
	gofmt -l .
	go vet ./...
	go test -race ./...

.PHONY: clean
clean:
	rm -rf $(DIST_DIR)
	rm -f $(BIN_DIR)/hyperlocal-agent $(BIN_DIR)/hyperlocal-relay
