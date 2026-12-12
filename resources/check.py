import sys
if sys.version_info < (3, 8):
    sys.exit("Python 3.8 minimum pour le démon LIP.")
if sys.argv[1:] == ["leap"]:
    try:
        from leap_client import dependency
        dependency()
    except (ImportError, RuntimeError) as exc:
        sys.exit(str(exc))
    print("LEAP prêt avec Python " + sys.version.split()[0] + ".")
