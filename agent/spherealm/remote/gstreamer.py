"""Pictures of a PipeWire stream, through GStreamer: libpipewire itself can hardly be used without a compiler."""
import ctypes
from ctypes import POINTER, byref, c_char_p, c_int, c_size_t, c_uint, c_uint64, c_void_p

from .helper import Problem

MISSING = ('{} is not installed on this computer, a Wayland desktop cannot be shown without it. Debian, Ubuntu: apt install gstreamer1.0-pipewire '
           'gstreamer1.0-plugins-base, Fedora, RHEL: dnf install pipewire-gstreamer gstreamer1-plugins-base, Arch: pacman -S gst-plugin-pipewire gst-plugins-base')
STOPPED, PLAYING = 1, 4
ENDED, FAILED = 1, 2  # kinds of messages
MILLISECOND = 1_000_000


class Mapped(ctypes.Structure):
    _fields_ = [('memory', c_void_p), ('flags', c_int), ('data', c_void_p), ('size', c_size_t), ('maxsize', c_size_t), ('reserved', c_void_p * 8)]


class Error(ctypes.Structure):
    _fields_ = [('domain', c_uint), ('code', c_int), ('message', c_char_p)]


class Layout(ctypes.Structure):
    """GstVideoMeta"""
    _fields_ = [('meta_flags', c_int), ('info', c_void_p), ('buffer', c_void_p), ('flags', c_int), ('format', c_int), ('id', c_int),
                ('width', c_uint), ('height', c_uint), ('planes', c_uint), ('offset', c_size_t * 4), ('stride', c_int * 4)]


class GStreamer:
    def __init__(self):
        for name, functions in {
            'libgstreamer-1.0.so.0': (
                ('gst_init_check', c_int, c_void_p, c_void_p, c_void_p), ('gst_element_factory_find', c_void_p, c_char_p),
                ('gst_parse_launch', c_void_p, c_char_p, POINTER(POINTER(Error))), ('gst_bin_get_by_name', c_void_p, c_void_p, c_char_p),
                ('gst_element_set_state', c_int, c_void_p, c_int), ('gst_element_get_bus', c_void_p, c_void_p),
                ('gst_bus_timed_pop_filtered', c_void_p, c_void_p, c_uint64, c_int),
                ('gst_message_parse_error', None, c_void_p, POINTER(POINTER(Error)), c_void_p),
                ('gst_sample_get_buffer', c_void_p, c_void_p), ('gst_sample_get_caps', c_void_p, c_void_p),
                ('gst_caps_get_structure', c_void_p, c_void_p, c_uint), ('gst_structure_get_int', c_int, c_void_p, c_char_p, POINTER(c_int)),
                ('gst_buffer_map', c_int, c_void_p, POINTER(Mapped), c_int), ('gst_buffer_unmap', None, c_void_p, POINTER(Mapped)),
                ('gst_mini_object_unref', None, c_void_p), ('gst_object_unref', None, c_void_p)),
            'libgstapp-1.0.so.0': (('gst_app_sink_try_pull_sample', c_void_p, c_void_p, c_uint64),),
            'libgstvideo-1.0.so.0': (('gst_buffer_get_video_meta', POINTER(Layout), c_void_p),),
        }.items():
            try:
                library = ctypes.CDLL(name)
            except OSError:
                raise Problem(MISSING.format(name)) from None
            for function, result, *arguments in functions:
                pointer = getattr(library, function)
                pointer.restype, pointer.argtypes = result, arguments
                setattr(self, function, pointer)
        if not self.gst_init_check(None, None, None):
            raise Problem('GStreamer cannot be started on this computer.')
        for element in ('pipewiresrc', 'videoconvert', 'appsink'):
            factory = self.gst_element_factory_find(element.encode())
            if not factory:
                raise Problem(MISSING.format(f'The part "{element}" of GStreamer'))
            self.gst_object_unref(factory)


class Stream:
    """The newest picture of a stream. It only sends one when something has changed."""

    def __init__(self, library: GStreamer, source: str):
        self.gst = library
        self.picture = None  # width, height, pixels
        error = POINTER(Error)()
        self.pipeline = library.gst_parse_launch(
            f'{source} ! videoconvert ! video/x-raw,format=BGRx ! appsink name=sink max-buffers=1 drop=true sync=false'.encode(), byref(error))
        if not self.pipeline or error:
            raise Problem(f'The picture of the screen cannot be read: {self._text(error)}')
        self.sink = library.gst_bin_get_by_name(self.pipeline, b'sink')
        self.bus = library.gst_element_get_bus(self.pipeline)
        library.gst_element_set_state(self.pipeline, PLAYING)

    @staticmethod
    def _text(error) -> str:
        return error.contents.message.decode(errors='replace') if error and error.contents.message else 'no reason was given'

    def read(self):
        """(width, height, pixels), the last one if there is nothing new, or None if there was none yet."""
        sample = self.gst.gst_app_sink_try_pull_sample(self.sink, 0 if self.picture else 250 * MILLISECOND)
        if sample:
            try:
                self.picture = self._pixels(sample) or self.picture
            finally:
                self.gst.gst_mini_object_unref(sample)
        return self.picture

    def problem(self) -> str:
        """Why it has ended, or nothing."""
        message = self.gst.gst_bus_timed_pop_filtered(self.bus, 0, FAILED)
        if message:
            error = POINTER(Error)()
            self.gst.gst_message_parse_error(message, byref(error), None)
            self.gst.gst_mini_object_unref(message)
            return self._text(error)
        message = self.gst.gst_bus_timed_pop_filtered(self.bus, 0, ENDED)
        if message:
            self.gst.gst_mini_object_unref(message)
            return 'it has ended'
        return ''

    def _pixels(self, sample):
        about = self.gst.gst_caps_get_structure(self.gst.gst_sample_get_caps(sample), 0)
        width, height = c_int(), c_int()
        for name, value in ((b'width', width), (b'height', height)):
            self.gst.gst_structure_get_int(about, name, byref(value))
        width, height = width.value, height.value
        buffer = self.gst.gst_sample_get_buffer(sample)
        # A row may be longer than what is seen of it
        layout = self.gst.gst_buffer_get_video_meta(buffer)
        start, stride = (layout.contents.offset[0], layout.contents.stride[0]) if layout else (0, width * 4)
        mapped = Mapped()
        if width < 1 or height < 1 or stride < width * 4 or not self.gst.gst_buffer_map(buffer, byref(mapped), 1):
            return None
        try:
            if mapped.size < start + stride * (height - 1) + width * 4:
                return None  # without a picture, only the mouse has moved
            if stride == width * 4:
                return width, height, ctypes.string_at(mapped.data + start, stride * height)
            return width, height, b''.join(ctypes.string_at(mapped.data + start + row * stride, width * 4) for row in range(height))
        finally:
            self.gst.gst_buffer_unmap(buffer, byref(mapped))

    def close(self) -> None:
        self.gst.gst_element_set_state(self.pipeline, STOPPED)
        for thing in (self.sink, self.bus, self.pipeline):
            self.gst.gst_object_unref(thing)
