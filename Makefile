.PHONY: zip

# Builds the archive that OpenCart imports. OpenCart reads the code of the extension in the name of the archive.
zip:
	rm -f shiplico.ocmod.zip
	git ls-files -co --exclude-standard admin catalog system install.json LICENSE.md | zip -q -@ shiplico.ocmod.zip
