.DEFAULT_GOAL := help
.PHONY: help install up generate show ics history slots lint check clean

PHP ?= php
CONFIG := config/config.php

help: ## Show this help (default)
	@printf '\ncalendar-tags - scheduler of the information consumption tags\n\n'
	@printf 'Usage:\n  make <target> [VAR=value ...]\n\nTargets:\n'
	@grep -E '^[a-zA-Z_-]+:.*?##' $(MAKEFILE_LIST) | awk -F':.*?##' '{printf "  %-12s %s\n", $$1, $$2}'
	@printf '\nVariables:\n'
	@printf '  START=YYYY-MM-DD  start of the generated period (default: today)\n'
	@printf '  DAYS=30           length of the generated period\n'
	@printf '  FROM=YYYY-MM-DD   start of the exported range (ics)\n'
	@printf '  TO=YYYY-MM-DD     end of the exported range (ics)\n'
	@printf '  OUT=FILE          name of the exported ICS file\n'
	@printf '  STRATEGIES=a,b    history strategies (balancePeriods, boostPriority, none)\n'
	@printf '\n'

install: ## Copy the example configuration to config/config.php
	@if [ -f $(CONFIG) ]; then echo "$(CONFIG) already exists — nothing to do"; exit 0; fi
	@cp config/config.example.php $(CONFIG) && echo "$(CONFIG) created — fill in your slots and tags"

up: ## Generate the schedule (30 days from today) and confirm it interactively
	$(PHP) scheduler.php up --start=$(or $(START),$(shell $(PHP) -r "echo date('Y-m-d');")) --days=$(or $(DAYS),30) $(if $(STRATEGIES),--strategies=$(STRATEGIES),)

generate: ## Generate the schedule without asking and write it to the state file
	$(PHP) scheduler.php generate --start=$(or $(START),$(shell $(PHP) -r "echo date('Y-m-d');")) --days=$(or $(DAYS),30) $(if $(STRATEGIES),--strategies=$(STRATEGIES),)

show: ## Print the stored schedule
	$(PHP) scheduler.php show $(if $(FROM),--from=$(FROM),) $(if $(TO),--to=$(TO),)

ics: ## Export the stored schedule as an all-day ICS file
	$(PHP) scheduler.php ics $(if $(FROM),--from=$(FROM),) $(if $(TO),--to=$(TO),) $(if $(OUT),--out=$(OUT),)

history: ## Print the state summary
	$(PHP) scheduler.php history

slots: ## Print which slots exist on which day
	$(PHP) scheduler.php slots $(if $(FROM),--from=$(FROM),) --days=$(or $(DAYS),30)

lint: ## Check the syntax of all PHP files
	@for f in scheduler.php bin/*.php src/*.php config/config.example.php; do \
		$(PHP) -l $$f || exit 1; \
	done
	@echo "lint: ok"

check: lint ## Lint the sources

clean: ## Remove the generated ICS files
	rm -f calendar_tags*.ics
