# Tab completion for mw in bash and zsh (after compinit). mw cli completions prints the
# candidates, which end in their own space or "="; without any, the shell completes file names.
if [ -n "$ZSH_VERSION" ]; then
	_mw() {
		local -a candidates
		# The words of this command up to the cursor, not the whole buffer.
		local line="${(j: :)words[1,CURRENT-1]} $PREFIX"
		candidates=(${(f)"$(mw cli completions --line="$line" 2>/dev/null)"})
		if (( ${#candidates} )); then
			compadd -Q -S '' -- "${candidates[@]}"
		else
			# An option's value is completed after its "=".
			compset -P '*='
			_files
		fi
	}
	compdef _mw mw
	return
fi

# The shell cuts the line at the cursor: COMP_POINT counts in the same units as the substring.
_mw_complete() {
	local IFS=$'\n'
	local line="${COMP_LINE:0:$COMP_POINT}"
	COMPREPLY=($(mw cli completions --line="$line" 2>/dev/null))
	# bash splits words at "@" too, and replaces only the part after it ($2): drop the rest.
	local word="${line##*[[:space:]]}"
	COMPREPLY=("${COMPREPLY[@]#"${word%"$2"}"}")
	if [ ${#COMPREPLY[@]} -gt 0 ] && type compopt >/dev/null 2>&1; then
		compopt -o nospace
	fi
}
if type compopt >/dev/null 2>&1; then
	complete -o default -F _mw_complete mw
else
	# bash 3.2 has no compopt, so file names get no space after them either.
	complete -o default -o nospace -F _mw_complete mw
fi
